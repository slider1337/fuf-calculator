"""Offline smoke test for the read-only migration inventory."""
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / "scripts/booking-handover.php"


@unittest.skipUnless(shutil.which("php"), "PHP CLI required")
class BookingHandoverTest(unittest.TestCase):
    def test_inventory_preserves_jobs_and_omits_personal_fields(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "fixture.sqlite"
            with sqlite3.connect(path) as db:
                for table in ("participation_jobs", "sync_jobs", "term_update_jobs"):
                    db.execute(f"CREATE TABLE {table}(id INTEGER,trip_id INTEGER,status TEXT)")
                db.executescript("""
                    ALTER TABLE term_update_jobs ADD COLUMN error_code TEXT;
                    ALTER TABLE term_update_jobs ADD COLUMN completed_at TEXT;
                    INSERT INTO term_update_jobs VALUES(4,3,'conflict','term_update_resolved','2026-12-01');
                    CREATE TABLE external_event_links(trip_id INTEGER,external_id TEXT);
                    CREATE TABLE registrations(id INTEGER,trip_id INTEGER);
                    CREATE TABLE registration_participants(id INTEGER,registration_id INTEGER,external_reference TEXT,name TEXT);
                    INSERT INTO external_event_links VALUES(3,'11');
                    INSERT INTO registrations VALUES(4,3);
                    INSERT INTO registration_participants VALUES(9,4,'123','Private name');
                    INSERT INTO participation_jobs VALUES(1,3,'succeeded');
                """)
            for blocked in (False, True):
                if blocked:
                    with sqlite3.connect(path) as db:
                        db.execute("INSERT INTO sync_jobs VALUES(7,3,'resume_pending')")
                        db.execute("INSERT INTO term_update_jobs VALUES(5,3,'conflict',NULL,'2026-12-01')")
                before = path.read_bytes()
                run = subprocess.run(["php", str(SCRIPT)], env={**os.environ, "DB_PATH": str(path)},
                                     capture_output=True, text=True)
                self.assertEqual(2 if blocked else 0, run.returncode, run.stderr)
                result = json.loads(run.stdout)
                self.assertEqual(2 if blocked else 0, result["openCount"])
                self.assertEqual("123", result["participationLinks"][0]["external_reference"])
                self.assertNotIn("Private name", run.stdout)
                self.assertEqual(before, path.read_bytes())
