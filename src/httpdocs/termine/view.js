'use strict';

const byId = (id) => document.getElementById(id);
const asDate = (value) => new Date(value + 'T00:00:00Z');
const dateFormat = new Intl.DateTimeFormat('de-DE', {
  timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric',
});
const headingFormat = new Intl.DateTimeFormat('de-DE', {
  timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
});

function element(tag, content, className) {
  const node = document.createElement(tag);
  if (content !== undefined) node.textContent = content;
  if (className) node.className = className;
  return node;
}

function render(data) {
  const timeFormat = new Intl.DateTimeFormat('de-DE', {
    timeZone: data.timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  });
  const localDateFormat = new Intl.DateTimeFormat('de-DE', {
    timeZone: data.timeZone, day: '2-digit', month: '2-digit', year: 'numeric',
  });
  const siteName = byId('site-name');
  siteName.textContent = data.siteName;
  siteName.hidden = !data.siteName;
  document.title = data.siteName ? 'Termine · ' + data.siteName : 'Termine';
  const period = byId('period');
  period.textContent = data.from === data.to ? dateFormat.format(asDate(data.from)) :
    dateFormat.format(asDate(data.from)) + ' – ' + dateFormat.format(asDate(data.to));
  period.hidden = false;

  const days = data.days.map((day) => {
    const section = element('section', undefined, 'day');
    section.append(element('h2', headingFormat.format(asDate(day.date))));
    const list = element('ul', undefined, 'items');
    for (const appointment of day.appointments) {
      const item = element('li', undefined, 'item');
      const start = new Date(appointment.start);
      const end = new Date(appointment.end);
      let time = appointment.allDay ? 'Ganztägig' : timeFormat.format(start);
      if (!appointment.allDay && end > start) {
        const endTime = timeFormat.format(end);
        time += localDateFormat.format(end) === localDateFormat.format(start)
          ? '–' + endTime : ' bis ' + localDateFormat.format(end) + ' ' + endTime;
      }
      item.append(element('span', time, 'time'), element('span', appointment.title, 'title'));
      list.append(item);
    }
    section.append(list);
    return section;
  });
  byId('appointments').replaceChildren(...days);
}

async function load() {
  const status = byId('status');
  const retry = byId('retry');
  status.hidden = false;
  status.textContent = 'Termine werden geladen …';
  retry.hidden = true;
  try {
    const response = await fetch('./api.php');
    if (!response.ok) throw new Error('Termine nicht verfügbar.');
    const data = await response.json();
    render(data);
    status.textContent = data.days.length ? '' : 'Für diesen Zeitraum sind keine Termine eingetragen.';
    status.hidden = data.days.length > 0;
  } catch {
    status.textContent = 'Die Termine konnten gerade nicht geladen werden.';
    retry.hidden = false;
  }
}

byId('retry').addEventListener('click', load);
load();
