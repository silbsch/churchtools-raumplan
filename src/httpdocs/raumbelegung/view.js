'use strict';

const byId = (id) => document.getElementById(id);
const day = 86_400_000;
const iso = (date) => new Date(date).toISOString().slice(0, 10);
const toDay = (date) => Date.parse(date + 'T00:00:00Z');
const weekOf = (timestamp) => timestamp - ((new Date(timestamp).getUTCDay() + 6) % 7) * day;
const dateFmt = new Intl.DateTimeFormat('de-DE', { timeZone: 'UTC', day: 'numeric', month: 'long' });
const fullDateFmt = new Intl.DateTimeFormat('de-DE', { timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric' });
const weekdayFmt = new Intl.DateTimeFormat('de-DE', { timeZone: 'UTC', weekday: 'short' });
const compactDateFmt = new Intl.DateTimeFormat('de-DE', { timeZone: 'UTC', day: '2-digit', month: '2-digit' });
let config;
let todayWeek;
let selectedWeek;
let lastWeek;
let timeFmt;
let loadId = 0;

function element(tag, text, className) {
  const node = document.createElement(tag);
  if (text !== undefined) node.textContent = text;
  if (className) node.className = className;
  return node;
}

async function get(url, options) {
  const response = await fetch(url, options);
  const body = await response.json();
  if (!response.ok) throw new Error(body.error || 'Die Seite konnte nicht geladen werden.');
  return body;
}

function renderSchedule(days) {
  const table = byId('calendar');
  const header = table.createTHead().insertRow();
  const roomTitle = element('th', 'Raum');
  roomTitle.scope = 'col';
  header.append(roomTitle);
  for (const day of days) {
    const timestamp = toDay(day.date);
    const label = element('th', weekdayFmt.format(timestamp), day.date === config.today ? 'today' : '');
    label.scope = 'col';
    label.append(element('span', compactDateFmt.format(timestamp), 'date'));
    header.append(label);
  }
  const body = table.createTBody();
  for (const room of config.rooms) {
    const row = body.insertRow();
    const name = element('th', room.name);
    name.scope = 'row';
    if (room.requestable && selectedWeek >= todayWeek) {
      const button = element('button', 'Anfragen', 'room-link');
      button.type = 'button';
      button.setAttribute('aria-label', room.name + ' anfragen');
      button.addEventListener('click', () => {
        byId('room').value = room.key;
        byId('date').value = iso(Math.max(selectedWeek, toDay(config.today)));
        byId('end-date').value = byId('date').value;
        byId('end-date').min = byId('date').value;
        byId('anfrage').scrollIntoView({ block: 'start' });
        byId('date').focus({ preventScroll: true });
      });
      name.append(button);
    }
    row.append(name);
    for (const day of days) {
      const cell = row.insertCell();
      const slots = day.slots[room.key];
      if (!slots.length) {
        cell.append(element('span', '—', 'empty'));
        cell.setAttribute('aria-label', 'Keine bestätigte Belegung');
      }
      for (const slot of slots) {
        const block = element('div', undefined, 'slot');
        block.append(element('strong', 'Belegt'));
        const start = timeFmt.format(Date.parse(slot.start));
        const end = slot.untilMidnight ? '24:00' : timeFmt.format(Date.parse(slot.end));
        block.append(element('span', slot.allDay ? 'Ganztägig' : start + '–' + end));
        cell.append(block);
      }
    }
  }
}

async function updateWeek() {
  const id = ++loadId;
  const table = byId('calendar');
  const status = byId('calendar-status');
  byId('table-wrap').hidden = true;
  byId('retry').hidden = true;
  status.hidden = false;
  status.textContent = 'Belegung wird geladen …';
  table.replaceChildren();
  byId('previous').disabled = false;
  byId('next').disabled = selectedWeek >= lastWeek;
  byId('current').disabled = selectedWeek === todayWeek;
  if (chooseWeek) chooseWeek.disabled = false;
  byId('week').textContent = dateFmt.format(selectedWeek) + ' – ' + fullDateFmt.format(selectedWeek + 6 * day);
  try {
    const { days } = await get('./api.php?action=schedule&from=' + iso(selectedWeek));
    if (id !== loadId) return;
    renderSchedule(days);
    status.hidden = true;
    byId('table-wrap').hidden = false;
  } catch {
    if (id !== loadId) return;
    status.textContent = 'Die Belegung konnte gerade nicht geladen werden.';
    byId('retry').hidden = false;
  }
}

function setupForm() {
  const rooms = config.rooms.filter(room => room.requestable);
  if (!rooms.length) return;
  const options = rooms.map((room) => {
    const option = element('option', room.name);
    option.value = room.key;
    return option;
  });
  byId('room').replaceChildren(...options);
  const date = byId('date');
  const endDate = byId('end-date');
  for (const input of [date, endDate]) {
    input.min = config.today;
    input.max = config.maxDate;
  }
  date.addEventListener('change', () => {
    endDate.min = date.value || config.today;
    if (!endDate.value || endDate.value < date.value) endDate.value = date.value;
  });
  if (config.privacyUrl) {
    const link = byId('privacy');
    link.href = config.privacyUrl;
    link.hidden = false;
  }
  byId('anfrage').hidden = false;
  const form = byId('request');
  const submit = byId('send');
  const feedback = byId('feedback');
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submit.disabled = true;
    feedback.hidden = false;
    feedback.classList.remove('error');
    feedback.textContent = 'Anfrage wird gesendet …';
    try {
      const data = await get('./api.php?action=requests', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Room-Request': '1' },
        body: JSON.stringify(Object.fromEntries(new FormData(form))),
      });
      form.reset();
      endDate.min = config.today;
      feedback.textContent = data.message;
    } catch (error) {
      feedback.classList.add('error');
      feedback.textContent = error instanceof TypeError
        ? 'Die Rückmeldung fehlt. Bitte frage bei der Gemeinde nach, bevor du die Anfrage erneut sendest.'
        : error.message;
    } finally {
      submit.disabled = false;
    }
  });
}

async function start() {
  try {
    config = await get('./api.php?action=config');
  } catch {
    byId('calendar-status').textContent = 'Die Seite konnte gerade nicht geladen werden.';
    byId('retry').hidden = false;
    return;
  }
  byId('site-name').textContent = config.siteName;
  byId('site-name').hidden = false;
  document.title = 'Raumbelegung · ' + config.siteName;
  byId('timezone').textContent = 'Ortszeit (' + config.timeZone + ')';
  timeFmt = new Intl.DateTimeFormat('de-DE', { timeZone: config.timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
  todayWeek = weekOf(toDay(config.today));
  lastWeek = weekOf(toDay(config.maxDate));
  selectedWeek = todayWeek;
  setupForm();
  await updateWeek();
}

const weekPicker = byId('week-picker');
const weekDate = byId('week-date');
const chooseWeek = byId('choose-week');
chooseWeek?.addEventListener('click', () => {
  weekDate.value = iso(selectedWeek);
  weekDate.max = iso(lastWeek + 6 * day);
  weekPicker.showModal();
  try {
    weekDate.showPicker?.();
  } catch {
    // The input remains usable if the browser blocks opening its picker here.
  }
});
byId('cancel-week')?.addEventListener('click', () => weekPicker.close());
byId('week-picker-form')?.addEventListener('submit', (event) => {
  event.preventDefault();
  const targetWeek = weekOf(toDay(weekDate.value));
  if (!Number.isFinite(targetWeek) || targetWeek > lastWeek) return;
  weekPicker.close();
  selectedWeek = targetWeek;
  updateWeek();
});

byId('previous').addEventListener('click', () => { selectedWeek -= 7 * day; updateWeek(); });
byId('next').addEventListener('click', () => { selectedWeek += 7 * day; updateWeek(); });
byId('current').addEventListener('click', () => { selectedWeek = todayWeek; updateWeek(); });
byId('retry').addEventListener('click', () => config ? updateWeek() : start());
start();
