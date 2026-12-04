#!/usr/bin/env python3
"""Explicitly invoked live HTTP contract checks. No discovery by the normal suite."""
import argparse
import base64
from datetime import datetime, timedelta, timezone
from decimal import Decimal, InvalidOperation
import hashlib
import hmac
import html
import json
import os
from pathlib import Path
import re
import signal
import sys
import time
import uuid
import unicodedata
from urllib.error import HTTPError, URLError
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import Request, build_opener, HTTPRedirectHandler


class CheckFailed(Exception):
    """Messages contain only controlled technical diagnostics, never response bodies."""


def require(condition, code):
    if not condition:
        raise CheckFailed(code)


def reference(value):
    if isinstance(value, dict):
        value = value.get("id")
    if isinstance(value, str) and value.startswith("https://easyverein.com/"):
        value = value.rstrip("/").rsplit("/", 1)[-1]
    require(not isinstance(value, bool) and re.fullmatch(r"[1-9][0-9]{0,18}", str(value)),
            "invalid_resource_reference")
    return str(value)


def decimal_equals(value, expected):
    if isinstance(value, bool) or not isinstance(value, (str, int, float)):
        return False
    text = str(value)
    if len(text) > 64 or not re.fullmatch(r"-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?", text):
        return False
    try:
        return Decimal(text) == Decimal(expected)
    except InvalidOperation:
        return False


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Http:
    def __init__(self, base):
        url = urlsplit(base)
        require(url.scheme == "https" and url.hostname and not url.username
                and not url.password and not url.query and not url.fragment,
                "https_base_url_required")
        self.base = base.rstrip("/") + "/"
        self.opener = build_opener(NoRedirect())

    def call(self, method, path, body=None, headers=None, expected=(200,)):
        require(not path.startswith(("/", "http")) and ".." not in path,
                "invalid_request_path")
        # Only fixed resource/method labels may appear in diagnostics. Never IDs,
        # query values, names, delegated tokens or remote response bodies.
        resource = path.split("/", 1)[0].split("?", 1)[0]
        resource = resource if resource in {"calendar", "member", "contact-details", "event",
                    "price-group", "participation", "integration"} else "resource"
        method_label = method if method in {"GET", "POST", "PATCH", "PUT", "DELETE"} else "METHOD"
        context = method_label + "_" + resource
        raw = b"" if body is None else json.dumps(body, separators=(",", ":")).encode()
        request = Request(self.base + path, data=raw if body is not None else None,
                          method=method, headers={"Accept": "application/json",
                                                  "Content-Type": "application/json",
                                                  **({"Cache-Control": "no-cache"} if method == "GET" else {}),
                                                  **(headers or {})})
        try:
            response = self.opener.open(request, timeout=20)
        except HTTPError as error:
            response = error
        except (URLError, TimeoutError, OSError):
            raise CheckFailed("http_outcome_unknown_" + context) from None
        with response:
            status = response.code
            # Do not read or log error bodies: they may contain personal data or secrets.
            require(status in expected, "unexpected_http_status_" + str(status) + "_" + context)
            if method == "DELETE" or status in (204, 404) or status >= 400:
                return status, None
            data = response.read(4_194_305)
            require(len(data) <= 4_194_304, "response_too_large")
            try:
                return status, json.loads(data)
            except (ValueError, UnicodeError):
                raise CheckFailed("invalid_json_response") from None


class Provider:
    def __init__(self, token):
        self.http = Http("https://easyverein.com/api/v3.0/")
        self.headers = {"Authorization": "Bearer " + token}

    def call(self, method, path, body=None, expected=(200,)):
        return self.http.call(method, path, body, self.headers, expected)

    def get(self, path):
        return self.call("GET", path)[1]

    def rows(self, resource, **query):
        # Validate provider cursors and retain every original filter.
        original = dict(query)
        query = {**query, "limit": "100"}
        seen = set()
        pages = set()
        for _ in range(100):
            encoded = urlencode(query)
            require(encoded not in pages, "repeated_collection_cursor")
            pages.add(encoded)
            data = self.get(resource + "/?" + encoded)
            require(isinstance(data, dict) and "next" in data and isinstance(data.get("results"), list),
                    "invalid_collection")
            for row in data["results"]:
                rid = reference(row)
                require(rid not in seen, "duplicate_collection_page")
                seen.add(rid)
                yield row
            if not data.get("next"):
                return
            next_url = urlsplit(data["next"])
            require(next_url.scheme == "https" and next_url.netloc == "easyverein.com"
                    and next_url.path == "/api/v3.0/" + resource + "/" and not next_url.fragment,
                    "unsafe_collection_cursor")
            parsed = parse_qs(next_url.query, keep_blank_values=True)
            require(all(len(values) == 1 for values in parsed.values()), "ambiguous_collection_cursor")
            query = {key: values[0] for key, values in parsed.items()}
            require(all(query.get(key) == str(value) for key, value in original.items()),
                    "collection_filter_changed")
        raise CheckFailed("collection_page_limit")


class Journal:
    def __init__(self, path, calculator, existing=False):
        self.path = Path(path)
        if existing:
            self.data = json.loads(self.path.read_text())
            require(re.fullmatch(r"fuf-api-test-[a-f0-9]{32}", self.data.get("marker", "")),
                    "invalid_journal_marker")
            require(self.data.get("calculator") == calculator, "journal_target_mismatch")
        else:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            # Refuse accidental reuse/overwrite, even on concurrent invocation.
            fd = os.open(self.path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            os.close(fd)
            self.data = {"marker": "fuf-api-test-" + uuid.uuid4().hex,
                         "calculator": calculator, "event": None, "event_post_pending": False}
            self.save()

    def save(self):
        temporary = self.path.with_suffix(".tmp")
        with open(os.open(temporary, os.O_CREAT | os.O_TRUNC | os.O_WRONLY, 0o600), "w") as out:
            json.dump(self.data, out)
            out.flush()
            os.fsync(out.fileno())
        os.replace(temporary, self.path)


class LiveCheck:
    def __init__(self, provider, calculator, journal, env):
        self.provider, self.calculator, self.journal, self.env = provider, calculator, journal, env
        self.marker = journal.data["marker"]

    def signed_headers(self, method, path):
        now = int(time.time())
        claims = {"serviceId": self.env["FUF_TEST_SERVICE_ID"],
                  "kid": self.env["FUF_TEST_KEY_ID"], "iss": self.env["FUF_TEST_ISSUER"],
                  "aud": self.env["FUF_INTEGRATION_AUDIENCE"],
                  "memberId": self.env["FUF_TEST_MEMBER_ID"], "iat": now, "exp": now + 60,
                  "nonce": uuid.uuid4().hex, "method": method, "target": "/" + path,
                  "bodyHash": hashlib.sha256(b"").hexdigest()}
        encoded = base64.urlsafe_b64encode(json.dumps(claims, separators=(",", ":")).encode()).rstrip(b"=")
        signature = hmac.new(self.env["FUF_TEST_SIGNING_KEY"].encode(), encoded, hashlib.sha256).hexdigest()
        return {"Authorization": "FuF " + encoded.decode() + "." + signature}

    def check_calculator(self, event):
        path = "integration/v1/events/" + event + "/route"
        self.calculator.call("GET", path, expected=(401,))
        headers = self.signed_headers("GET", path)
        _, route = self.calculator.call("GET", path, headers=headers)
        require(isinstance(route, dict) and route.get("route") == "legacy"
                and isinstance(route.get("contractVersion"), str), "calculator_route_contract")
        # An event created only at the provider must not acquire a Calculator trip.
        self.calculator.call("GET", path, headers=headers, expected=(401,))
        path = "integration/v1/events/" + event + "/trip"
        self.calculator.call("GET", path, headers=self.signed_headers("GET", path), expected=(404,))
        print("PASS calculator: delegation, route, replay protection, unmapped event")

    def create(self, resource, body, endpoint=None):
        _, row = self.provider.call("POST", endpoint or resource + "/", body, (200, 201))
        return reference(row)

    def check_price_group_update(self, group, event):
        path = "price-group/" + group + "/"
        query = "?query={id,event,name,description,selling_price}"
        before = self.provider.get(path + query)
        require(reference(before) == group and reference(before.get("event")) == event
                and before.get("description") == self.marker, "price_group_ownership_unproven")
        expected = "API Test geändert"
        # Match the actual Calculator PriceGroupService contract: label + price.
        _, patched = self.provider.call("PATCH", path, {"name": expected, "selling_price": 1.75})
        after = self.provider.get(path + query)
        require(reference(after) == group and reference(after.get("event")) == event
                and after.get("description") == self.marker, "price_group_readback_reference_mismatch")
        actual = after.get("name")
        price_ok = decimal_equals(after.get("selling_price"), "1.75")
        if actual == expected and price_ok:
            print("PASS price_group_name_and_price_update", flush=True)
            return True
        # Diagnostics are booleans/type labels only; never dump provider values.
        diagnostic = {"name_present": "name" in after,
                      "name_is_string": isinstance(actual, str),
                      "unchanged": actual == before.get("name"),
                      "patch_name_matches": isinstance(patched, dict) and patched.get("name") == expected,
                      "price_matches": price_ok,
                      "price_unchanged": after.get("selling_price") == before.get("selling_price"),
                      "html_encoded_match": isinstance(actual, str) and html.unescape(actual) == expected,
                      "unicode_normalized_match": isinstance(actual, str) and unicodedata.normalize("NFC", actual) == expected}
        print("FAIL price_group_name_update " + json.dumps(diagnostic), flush=True)
        return False

    def check_participation_price(self, row, group, companion):
        groups = row.get("participation_price_groups")
        entry = groups[0] if isinstance(groups, list) and len(groups) == 1 and isinstance(groups[0], dict) else {}
        try:
            group_ok = reference(entry.get("price_group")) == group
        except CheckFailed:
            group_ok = False
        pieces_ok = decimal_equals(entry.get("pieces"), "1")
        if isinstance(groups, list) and len(groups) == 1 and group_ok and pieces_ok:
            return True
        diagnostic = {"is_guest": companion, "assignments_is_list": isinstance(groups, list),
                      "assignment_count": len(groups) if isinstance(groups, list) else None,
                      "group_matches": group_ok, "pieces_is_string": isinstance(entry.get("pieces"), str),
                      "pieces_equal_one": pieces_ok}
        print("FAIL participation_price_group " + json.dumps(diagnostic), flush=True)
        return False

    def run(self):
        calendar = reference(self.env["FUF_TEST_CALENDAR_ID"])
        member = self.provider.get("member/" + reference(self.env["FUF_TEST_MEMBER_ID"]) + "/?query={id,contact_details{id},related_members{id,related_member,editable_by_related_members,contact_details{id}}}")
        require(reference(member) == self.env["FUF_TEST_MEMBER_ID"], "test_member_mismatch")
        require(isinstance(member.get("related_members"), list), "managed_members_unavailable")
        contact = reference(member.get("contact_details"))
        matches = list(self.provider.rows("member", contact_details=contact, query="{id,contact_details{id}}"))
        require(len(matches) == 1 and reference(matches[0]) == reference(member)
                and reference(matches[0].get("contact_details")) == contact, "import_contact_member_mismatch")
        sample = next(iter(self.provider.rows("member", query="{id,contact_details{id}}")), None)
        require(sample is not None and reference(sample) and reference(sample.get("contact_details")),
                "import_member_collection_shape")
        address = self.provider.get("contact-details/" + contact + "/?query={id,primary_email}")
        require(reference(address) == contact and str(address.get("primary_email", "")).strip().lower() == "me@benna.me",
                "test_contact_email_must_be_me_at_benna_me")
        require(reference(self.provider.get("calendar/" + calendar + "/?query={id}")) == calendar,
                "test_calendar_mismatch")
        start = datetime.now(timezone.utc) + timedelta(days=30)
        self.journal.data["event_post_pending"] = True
        self.journal.save()  # Persist intent before the potentially ambiguous POST.
        event = self.create("event", {"name": self.marker, "note": self.marker,
                            "calendar": int(calendar), "start": start.isoformat(),
                            "end": (start + timedelta(hours=1)).isoformat(), "access": 2,
                            "is_public": False, "show_memberarea": False, "max_participators": 4,
                            "allow_multiple_price_groups_per_participation": False})
        self.journal.data.update(event=event, event_post_pending=False)
        self.journal.save()
        self.check_calculator(event)
        self.provider.call("PATCH", "event/" + event + "/", {"prologue": "<p>" + self.marker + "</p>"})
        row = self.provider.get("event/" + event + "/?query={id,note,prologue}")
        require(row.get("note") == self.marker and self.marker in row.get("prologue", ""),
                "event_update_not_persisted")
        # Exercise the free-event endpoint before adding any price groups.
        free = self.create("participation", {"participation_event": int(event),
            "participation_address": int(contact), "description": self.marker, "state": 1})
        free_path = "participation/" + free + "/"
        previous = None
        for state in (1, 0, 1):
            if previous is not None:
                self.provider.call("PATCH", free_path, {"state": state})
            saved = self.provider.get(free_path + "?query={id,participation_event,description,state}")
            require(reference(saved) == free and reference(saved.get("participation_event")) == event
                    and saved.get("description") == self.marker and saved.get("state") == state,
                    "free_participation_state_not_persisted")
            previous = state
        self.delete("participation", free)

        group = self.create("price-group", {"event": int(event), "name": "API Test Erwachsene",
                            "description": self.marker, "selling_price": 1.25, "pieces": -1,
                            "maximum_pieces_per_participation": 1})
        price_group_name_ok = self.check_price_group_update(group, event)
        failures = [] if price_group_name_ok else ["price_group_update_not_persisted"]
        body = {"participation_event": int(event), "participation_address": int(contact),
                "state": 1, "description": self.marker,
                "participation_price_groups": [{"price_group": int(group), "pieces": 1}]}
        endpoint = "participation/create-participation-with-price-groups/"
        parent = self.create("participation", body, endpoint)
        guest = self.create("participation", {**body, "is_companion": True,
                            "companion_name": self.marker, "parent": int(parent)}, endpoint)
        for rid, companion in ((parent, False), (guest, True)):
            row = self.provider.get("participation/" + rid + "/?query={id,participation_event,participation_address,description,state,is_companion,parent,companion_name,participation_price_groups{id,price_group,pieces}}")
            require(reference(row) == rid and reference(row.get("participation_event")) == event
                    and reference(row.get("participation_address")) == contact
                    and row.get("description") == self.marker and row.get("state") == 1
                    and row.get("is_companion") is companion, "participation_contract")
            if not self.check_participation_price(row, group, companion):
                failures.append("participation_price_group_contract_" + ("guest" if companion else "member"))
            if companion:
                require(reference(row.get("parent")) == parent and row.get("companion_name") == self.marker,
                        "guest_parent_contract")
        # Use the same contact/event scope as WordPress when recovering a lost write.
        roster = self.provider.rows("participation", participation_event=event,
            query="{id,participation_event,participation_address{id,name,date_of_birth},state,is_companion,companion_name,parent,description,participation_price_groups{id,participation,price_group,pieces}}")
        require(sorted(reference(item) for item in roster) == sorted([parent, guest]), "import_event_roster_mismatch")
        scoped = list(self.provider.rows("participation", participation_address=contact,
            participation_event=event, query="{id,participation_address,participation_event,state,is_companion,companion_name,parent,participation_price_groups{id,participation,price_group,pieces}}"))
        require(sorted(reference(item) for item in scoped) == sorted([parent, guest]),
                "family_readback_not_unique")
        for item in scoped:
            require(reference(item.get("participation_address")) == contact
                    and reference(item.get("participation_event")) == event, "family_readback_wrong_scope")
        stock = self.provider.get("price-group/" + group + "/?query={id,event,pieces,maximum_pieces_per_participation}")
        require(reference(stock) == group and reference(stock.get("event")) == event
                and decimal_equals(stock.get("pieces"), "-1")
                and decimal_equals(stock.get("maximum_pieces_per_participation"), "1"), "price_group_capacity_contract")
        if not failures:
            replacement = self.create("price-group", {"event": int(event), "name": "API Test Wechsel",
                "description": self.marker, "selling_price": 1.25, "pieces": -1,
                "maximum_pieces_per_participation": 1})
            detail = "participation/" + parent + "/?query={id,participation_price_groups{id,price_group,pieces}}"
            assignment = self.provider.get(detail)["participation_price_groups"][0]
            self.provider.call("PATCH", "participation-price-group/" + reference(assignment) + "/",
                               {"price_group": int(replacement)})
            require(self.check_participation_price(self.provider.get(detail), replacement, False),
                    "price_assignment_change_not_persisted")
        for rid in (guest, parent):
            self.provider.call("PATCH", "participation/" + rid + "/", {"state": 0})
            require(self.provider.get("participation/" + rid + "/?query={id,state}").get("state") == 0,
                    "cancellation_not_persisted")
        print("PASS easyverein: event, description, member, guest, cancellations", flush=True)
        require(not failures, "contract_checks_failed_" + "__".join(failures))

    def delete(self, resource, rid):
        path = resource + "/" + reference(rid) + "/"
        self.provider.call("DELETE", path, expected=(200, 202, 204, 404))
        self.provider.call("GET", path, expected=(404,))

    def cleanup(self):
        data = self.journal.data
        event = data["event"]
        if event is None and data["event_post_pending"]:
            matches = [row for row in self.provider.rows("event", search=self.marker,
                       query="{id,note}") if row.get("note") == self.marker]
            require(len(matches) == 1, "event_post_outcome_unresolved_keep_journal")
            event = data["event"] = reference(matches[0])
            data["event_post_pending"] = False
            self.journal.save()
        if event is not None:
            status, row = self.provider.call("GET", "event/" + reference(event) + "/?query={id,note}",
                                             expected=(200, 404))
            if status != 404:
                require(reference(row) == event and row.get("note") == self.marker,
                        "cleanup_event_ownership_unproven")
                people = list(self.provider.rows("participation", participation_event=event,
                              query="{id,participation_event,description,is_companion}"))
                groups = list(self.provider.rows("price-group", event=event,
                              query="{id,event,description}"))
                require(all(row.get("description") == self.marker and
                            reference(row.get("participation_event")) == event for row in people)
                        and all(row.get("description") == self.marker and
                            reference(row.get("event")) == event for row in groups),
                        "cleanup_foreign_child_detected")
                errors = []
                for row in sorted(people, key=lambda row: not row.get("is_companion", False)):
                    try:
                        self.delete("participation", reference(row))
                    except CheckFailed as error:
                        errors.append(str(error))
                require(not errors, "cleanup_participations_failed")
                for row in groups:
                    try:
                        self.delete("price-group", reference(row))
                    except CheckFailed as error:
                        errors.append(str(error))
                require(not errors, "cleanup_price_groups_failed")
                self.delete("event", event)
        self.journal.path.unlink()
        print("PASS cleanup: own test data removed and absence verified")


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--run-live", action="store_true", help="Required explicit manual invocation")
    parser.add_argument("--journal", required=True, help="Durable local path; must not exist on new runs")
    parser.add_argument("--cleanup-only", action="store_true", help="Resume cleanup from existing journal")
    args = parser.parse_args(argv)
    require(args.run_live, "manual_run_live_flag_required")
    keys = ["EASYVEREIN_API_TOKEN", "FUF_TEST_CALCULATOR_URL"]
    if not args.cleanup_only:
        keys += ["FUF_TEST_CALENDAR_ID", "FUF_TEST_MEMBER_ID", "FUF_TEST_SERVICE_ID",
                 "FUF_TEST_KEY_ID", "FUF_TEST_ISSUER", "FUF_INTEGRATION_AUDIENCE", "FUF_TEST_SIGNING_KEY"]
    require(all(os.environ.get(key) for key in keys), "required_environment_missing")
    env = dict(os.environ)
    calculator = Http(env["FUF_TEST_CALCULATOR_URL"])
    require(urlsplit(calculator.base).path == "/", "calculator_url_must_be_origin")
    if not args.cleanup_only:
        require(len(env["FUF_TEST_SIGNING_KEY"]) >= 32, "signing_key_too_short")
        reference(env["FUF_TEST_MEMBER_ID"])
        reference(env["FUF_TEST_CALENDAR_ID"])
    journal = Journal(args.journal, calculator.base, existing=args.cleanup_only)
    check = LiveCheck(Provider(env["EASYVEREIN_API_TOKEN"]), calculator, journal, env)
    def interrupted(signum, frame):
        raise CheckFailed("interrupted")
    previous = {sig: signal.signal(sig, interrupted) for sig in (signal.SIGTERM, signal.SIGINT)}
    failed = False
    try:
        if not args.cleanup_only:
            check.run()
    except CheckFailed as error:
        print("FAIL checks: " + str(error) + "; attempting cleanup", file=sys.stderr)
        failed = True
    except (Exception, KeyboardInterrupt):
        print("FAIL runner; attempting cleanup (details suppressed)", file=sys.stderr)
        failed = True
    finally:
        # Further normal termination signals must not interrupt cleanup itself.
        for sig in previous:
            signal.signal(sig, signal.SIG_IGN)
        try:
            check.cleanup()
        except CheckFailed as error:
            print("FAIL cleanup: " + str(error), file=sys.stderr)
            print("Keep journal and rerun with --cleanup-only", file=sys.stderr)
            failed = True
        except Exception:
            print("FAIL cleanup; keep journal and rerun with --cleanup-only", file=sys.stderr)
            failed = True
        finally:
            for sig, handler in previous.items():
                signal.signal(sig, handler)
    return 1 if failed else 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception:
        print("FAIL configuration or journal; no secrets/response bodies logged", file=sys.stderr)
        sys.exit(1)
