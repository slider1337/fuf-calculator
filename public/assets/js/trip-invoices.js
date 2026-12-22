'use strict';

document.getElementById('trip-invoices')?.addEventListener('click', async () => {
  const url = '/api/trips/' + byId('tripFormId').value + '/invoices';
  const dialog = byId('invoice-dialog'), rows = byId('invoice-rows');
  const summary = byId('invoice-summary'), submit = byId('invoice-create');
  const all = byId('invoice-all'), close = byId('invoice-close');
  const refresh = byId('invoice-refresh');
  refresh.disabled = true;
  refresh.onclick = () => {
    dialog.close();
    byId('trip-invoices').click();
  };
  let busy = false;
  close.onclick = () => dialog.close();
  dialog.oncancel = e => { if (busy) e.preventDefault(); };
  rows.replaceChildren();
  summary.textContent = 'Rechnungen und Mitglieder werden geladen …';
  submit.disabled = all.disabled = true;
  dialog.showModal();
  const active = () => dialog.open && close.onclick === closeHandler;
  const closeHandler = close.onclick;
  let data;
  try {
    data = await api(url);
  } catch (error) {
    if (active()) refresh.disabled = false;
    if (active()) summary.textContent = 'Vorschau nicht verfügbar. easyVerein-Zugang und API-Limit prüfen.';
    return;
  }
  if (!active()) return;
  refresh.disabled = false;

  function render() {
    rows.replaceChildren();
    const choices = [];
    function update() {
      const selected = choices.filter(c => c.box.checked && !c.box.disabled);
      submit.disabled = !selected.length;
      all.disabled = !choices.some(c => !c.box.disabled);
      all.textContent = choices.every(c => c.box.disabled || c.box.checked) ? 'Auswahl aufheben' : 'Alle auswählen';
      summary.textContent = data.charges.length
        ? selected.length + ' ausgewählt · ' + formatCurrency(selected.reduce((sum,c) => sum+c.group.cents,0)/100)
        : 'Keine bestätigten Anmeldungen vorhanden.';
      return selected;
    }
    for (const group of data.charges) {
      const card = document.createElement('div');
      card.className = 'border-top py-3';
      const label = document.createElement('label');
      label.className = 'd-flex align-items-center gap-2 fw-bold';
      const box = document.createElement('input');
      box.type = 'checkbox';
      box.className = 'form-check-input m-0';
      box.disabled = !!group.status || !!group.problem || group.cents <= 0;
      label.append(box, group.name + ' · ' + formatCurrency(group.cents/100));
      card.append(label);
      for (const item of group.items) {
        const line = document.createElement('div');
        line.className = 'd-flex justify-content-between gap-2';
        const price = document.createElement('span');
        price.className = 'text-nowrap';
        price.textContent = formatCurrency(item.cents / 100);
        line.append(item.name, price);
        card.append(line);
      }
      if (!group.items.length) card.append(group.title);
      const result = document.createElement('div');
      result.setAttribute('role','status');
      result.textContent = group.problem || (group.deletedDraft ? 'Entwurf ' + group.deletedDraft + ' im Papierkorb. Neuer Entwurf möglich.' : '');
      if (group.status) result.textContent = group.status === '?' ? 'Status offen – in easyVerein prüfen.' : 'Bereits erstellt · ID ' + group.status;
      if (group.invoiceNotice) result.textContent = 'ID ' + group.status + ' · ' + group.invoiceNotice;
      card.append(result);
      rows.append(card);
      choices.push({box,group,result});
      box.onchange = update;
    }
    all.onclick = () => {
      const check = choices.some(c => !c.box.disabled && !c.box.checked);
      choices.forEach(c => { if (!c.box.disabled) c.box.checked = check; });
      update();
    };
    submit.onclick = async () => {
      const selected = update();
      if (busy || !selected.length || !confirm(summary.textContent + ' – Entwürfe in easyVerein erstellen?')) return;
      busy = refresh.disabled = close.disabled = submit.disabled = all.disabled = true;
      rows.inert = true;
      let count = 0;
      for (const {box,group,result} of selected) {
        const {key,version} = group;
        result.textContent = 'Wird erstellt …';

        let response;
        try {
          response = await api(url, {method:'POST',body:JSON.stringify({key,version})});
        } catch {
          result.textContent = 'Übertragung nicht bestätigt. Vorschau neu öffnen und Status prüfen.';
          break;
        }
        if (response.status !== 'created') {
          result.textContent = ({
            '400':'easyVerein hat die Rechnungsdaten abgelehnt.',
            '401':'easyVerein-Zugang prüfen.', '403':'Schreibrecht für Rechnungen fehlt.',
            '429':'API-Limit erreicht. Später erneut versuchen.'
          })[response.status] || 'Status offen – in easyVerein prüfen.';
          break;
        }
        result.textContent = 'Entwurf erstellt · ID ' + response.id;
        box.checked = false;
        box.disabled = true;
        count++;
      }
      summary.textContent = count + ' von ' + selected.length + ' erstellt. Für weitere Rechnungen Status aktualisieren.';
      busy = refresh.disabled = close.disabled = false;
      rows.inert = false;
      rows.querySelectorAll('button,select,input').forEach(el => el.disabled = true);
    };
    update();
  }
  render();
});
