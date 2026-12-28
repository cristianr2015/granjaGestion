const $ = (selector) => document.querySelector(selector);
const money = new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS', maximumFractionDigits: 2 });
const units = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 3 });
const kg = (value) => units.format(value) + ' kg';
const dateText = (value) => value.split('-').reverse().join('/');
const dateTimeText = (value) => {
  const [date, time] = value.split(' ');
  return `${dateText(date)} ${time}`;
};

function isoDateInput(value) {
  const match = /^(\d{2})\/?(\d{2})\/?(\d{4})$/.exec(value.trim());
  if (!match || (value.includes('/') && !/^\d{2}\/\d{2}\/\d{4}$/.test(value.trim()))) return '';
  const [, day, month, year] = match;
  const iso = `${year}-${month}-${day}`;
  const date = new Date(iso + 'T00:00:00Z');
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0,10) === iso ? iso : '';
}
const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (symbol) =>
  ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[symbol]);
const state = { session: null, data: null, settings: null, month: '', report: [], reportRequest: 0,
  animalSales: null, saleFilter: '', cash: null, raffles: null, raffle: null, activity: null, activityActor: '', activityBefore: '',
  view: 'dashboard', editor: null };
const saleStatuses = {pending: 'Pendiente', delivered: 'Entregado', paid: 'Cobrado'};
const accountNames = {cash: 'Efectivo', mp: 'Mercado Pago'};
const accountField = (label = 'Cuenta', optional = false, partnerFunding = false) => `<label>${label}<select name="account" ${optional ? '' : 'required'}>
  <option value="">${optional ? 'Sin movimiento en caja' : 'Seleccionar'}</option>
  <option value="cash">Efectivo</option><option value="mp">Mercado Pago</option>
  ${partnerFunding ? '<option value="partner">Aporte de socios</option>' : ''}</select></label>`;
const monthlyExpenses = (month) => Number(month.animals) + Number(month.feed) + Number(month.general);
const monthlyReceipts = (month) => Number(month.sales_collected) + Number(month.raffles_collected);
const monthlyDifference = (month) => monthlyReceipts(month) - monthlyExpenses(month);
function fundingUnits(value, places = 2) {
  if (!/^\d{1,16}(\.\d{1,3})?$/.test(value)) return 0n;
  const [whole, decimal = ''] = value.split('.');
  if (decimal.length > places) return 0n;
  return BigInt(whole) * 10n ** BigInt(places) + BigInt(decimal.padEnd(places,'0'));
}
const formatFundingCents = (cents) => money.format(`${cents / 100n}.${String(cents % 100n).padStart(2,'0')}`);
const fundingDetails = (value) => JSON.parse(value).map((item) =>
  `${escape(item.name)} · ${money.format(item.amount)}`).join('<br>');

function partnerFundingFields() {
  const partners = state.settings.partners.filter((item) => Number(item.active));
  return `<fieldset id="purchase-funding" class="wide purchase-funding" hidden disabled><legend>Importe que pagó cada socio</legend>
    <div class="fields">${partners.map((item) =>
      `<label>${escape(item.name)} ($)<input name="partner_amount[${item.id}]" data-partner-amount type="number" min="0" step="0.01" placeholder="0,00"></label>`).join('')}</div>
    ${partners.length ? '<p id="purchase-funding-total" aria-live="polite"></p>' :
      '<p>Agregá o activá un socio en Configuración para usar este medio de pago.</p>'}</fieldset>`;
}

function updateFundingTotal(form) {
  const summary = $('#purchase-funding-total');
  if (!summary || form.elements.account.value !== 'partner') return;
  const price = fundingUnits(form.elements.purchase_price?.value ?? '');
  const quantity = fundingUnits(form.elements.quantity?.value ?? '', 3);
  const total = form.elements.amount ? fundingUnits(form.elements.amount.value)
    : form.elements.purchase_mode?.value === 'lot' ? price : (price * quantity + 500n) / 1000n;
  const contributed = Array.from(form.querySelectorAll('[data-partner-amount]'))
    .reduce((sum, input) => sum + fundingUnits(input.value), 0n);
  const difference = total - contributed;
  const progress = difference > 0n ? `Faltan ${formatFundingCents(difference)}` :
    difference < 0n ? `Excedente de ${formatFundingCents(-difference)}` : 'Total cubierto';
  summary.textContent = `Aportado ${formatFundingCents(contributed)} de ${formatFundingCents(total)} · ${total ? progress : 'Ingresá el importe total'}`;
}

function updateReservationEstimate(form) {
  const preview = $('#reservation-estimate');
  if (!preview) return;
  const weight = fundingUnits(form.elements.estimated_weight_kg.value, 3);
  const priceInput = form.elements.price_per_kg;
  const price = fundingUnits(priceInput.value);
  preview.hidden = !weight || !priceInput.value || !priceInput.validity.valid;
  if (!preview.hidden) preview.textContent = 'Total estimado: ' + formatFundingCents((weight * price + 500n) / 1000n);
}
const activityNames = {
  createLot:'Compra de animales',updateLot:'Edición de lote',createForage:'Alta de alimento',updateMinimum:'Cambio de stock mínimo',
  purchase:'Compra de alimentos',consumption:'Consumo de alimentos',createReservation:'Reserva',rescheduleReservation:'Reprogramación',
  cancelReservation:'Cancelación',deliverSale:'Entrega',collectSale:'Cobro',createWeightedSale:'Venta por peso',sale:'Venta por lote',
  updateWeightedSaleStatus:'Cambio de estado de venta',createExpense:'Gasto general',cashTransfer:'Transferencia',cashAdjustment:'Ajuste manual de caja',
  saveOpening:'Saldos iniciales',createContribution:'Aporte',savePartner:'Guardado de socio',saveSpecies:'Guardado de especie',
  deleteSpecies:'Eliminación de especie',saveSMTP:'Configuración SMTP',saveTelegram:'Configuración de Telegram',
  saveTheme:'Cambio de tema',saveLogo:'Cambio de logo',resetLogo:'Restauración del logo',
  createUser:'Alta de usuario',changePassword:'Cambio de contraseña',
  updateUser:'Edición de usuario',deleteUser:'Eliminación de usuario',resetUserPassword:'Restablecimiento de contraseña',
  assignSaleSeller:'Asignación de vendedor',
  editFarmSale:'Edición de reserva o venta',deleteFarmSale:'Eliminación de reserva o venta',
  createRaffle:'Creación de rifa',saveRaffleTicket:'Registro de número de rifa',
};
const sellerOptions = (id, previousName) => `<option value="" disabled ${id == null ? 'selected' : ''}>Sin asignar</option>` +
  (id && previousName && !state.settings.sellers.some((user) => Number(user.id) === Number(id))
    ? `<option value="${id}" disabled selected>${escape(previousName)} (eliminado)</option>` : '') +
  state.settings.sellers.map((user) => `<option value="${user.id}" ${Number(id) === Number(user.id) ? 'selected' : ''}>
    ${escape(user.username)}</option>`).join('');

function showToast(message, tone = 'success') {
  const toast = document.createElement('div');
  toast.className = `toast toast--${tone}`;
  toast.innerHTML = `<span class="toast-icon" aria-hidden="true">${tone === 'success' ? '✓' : '!'}</span>
    <p></p><button type="button" aria-label="Cerrar notificación">×</button>`;
  toast.querySelector('p').textContent = message;
  const close = () => {
    clearTimeout(timer);
    toast.remove();
  };
  const timer = setTimeout(close, tone === 'success' ? 4500 : 8000);
  toast.querySelector('button').addEventListener('click', close);
  $('#toasts').append(toast);
}

async function api(action, form, params = {}) {
  const response = await fetch('/api?' + new URLSearchParams({action, ...params}), form ? {
    method: 'POST', body: form, headers: { 'X-CSRF-Token': state.session.csrf },
  } : {});
  const data = await response.json();
  if (!response.ok) {
    const error = new Error(data.error);
    error.status = response.status;
    throw error;
  }
  return data;
}

const logoURL = '/api?action=logo';
function refreshLogo() {
  const image = new Image();
  image.alt = '';
  image.onload = () => {
    document.querySelectorAll('.brand .brand-mark').forEach(mark => mark.replaceChildren(image.cloneNode()));
  };
  image.onerror = () => {
    document.querySelectorAll('.brand .brand-mark').forEach(mark => { mark.textContent = '✦'; });
  };
  image.src = logoURL;
}
refreshLogo();

function sessionView() {
  const user = state.session?.user;
  $('#workspace').hidden = !user;
  $('#login').hidden = Boolean(user);
  if (user) {
    $('#account-name').textContent = user.name;
    $('#users-nav').hidden = !user.admin;
  } else {
    state.data = null;
    state.settings = null;
    state.month = '';
    state.report = [];
    state.animalSales = null;
    state.saleFilter = '';
    state.cash = null;
    state.raffles = null;
    state.raffle = null;
    state.activity = null;
    state.activityActor = '';
    state.activityBefore = '';
    state.reportRequest++;
    document.documentElement.removeAttribute('data-theme');
    state.view = 'dashboard';
    $('#content').replaceChildren();
    $('#app-status').textContent = '';
  }
}

async function refresh() {
  try {
    [state.data, state.settings] = await Promise.all([api('data'), api('settings')]);
    document.documentElement.dataset.theme = state.settings.theme;
    if (!state.month) state.month = state.data.today.slice(0, 7);
    if (state.view === 'contributions') {
      await loadReport(state.month);
      return;
    }
    if (['animalSales','cash','raffles'].includes(state.view)) await loadCommerceView(state.view);
    if (state.view === 'activity' || state.view === 'users') await loadActivity();
    render();
  } catch (error) {
    if (error.status === 401) {
      state.session = await api('session');
      sessionView();
      $('#login-status').textContent = error.message;
    } else {
      $('#app-status').textContent = error.message;
      if (!state.data) $('#content').innerHTML = '<button class="secondary" data-action="refresh">Volver a cargar</button>';
    }
  }
}

async function loadActivity() {
  const session = state.session;
  const params = {actor: state.activityActor};
  if (state.activityBefore) params.before = state.activityBefore;
  try {
    const result = await api('activity', null, params);
    if (session === state.session) state.activity = result;
  } catch (error) {
    if (session === state.session) showToast(error.message, 'error');
  }
}

async function loadCommerceView(view) {
  const session = state.session;
  try {
    const result = await api(view === 'animalSales' ? 'weightedSales' : view);
    if (state.session === session) state[view] = view === 'animalSales' ? result.sales : view === 'raffles' ? result.raffles : result;
  } catch (error) {
    if (state.session === session && state.view === view) $('#app-status').textContent = error.message;
  }
}

async function loadReport(month) {
  const request = ++state.reportRequest;
  try {
    const result = await api('contributions', null, {month});
    if (request !== state.reportRequest || state.view !== 'contributions') return;
    state.month = result.month;
    state.report = result.report;
    render();
  } catch (error) {
    if (request !== state.reportRequest || state.view !== 'contributions') return;
    $('#app-status').textContent = error.message;
    render();
  }
}

const button = (label, action, id = '', primary = false) =>
  `<button type="button" class="${primary ? 'primary' : 'secondary'}" data-action="${action}" data-id="${id}">${label}</button>`;
const heading = (title, detail, action = '') =>
  `<header class="page-heading"><div><h1 id="section-title">${title}</h1><p>${detail}</p></div>${action}</header>`;
const empty = (message) => `<p class="empty">${message}</p>`;
const lowStock = (item) => Number(item.stock) <= Number(item.minimum);
function table(columns, rows, message, layout = '') {
  if (!rows.length) return empty(message);
  const headings = columns.map((name) => `<th scope="col">${escape(name)}</th>`).join('');
  const body = rows.map((cells) => {
    const values = cells.map((cell, index) =>
      `<td data-label="${escape(columns[index])}"><div class="record-value">${cell}</div></td>`).join('');
    return `<tr>${values}</tr>`;
  }).join('');
  return `<div class="table-wrap ${layout}"><table><thead><tr>${headings}</tr></thead><tbody>${body}</tbody></table></div>`;
}

function dashboard(data) {
  const month = data.months.at(-1);
  const alerts = data.forage.filter(lowStock);
  const total = monthlyExpenses(month);
  const expenseCategories = [
    ['animals','Compra de animales'],
    ['feed','Forraje y alimentos'],
    ['general','Gastos generales'],
  ];
  const receiptCategories = [['sales_collected','Ventas cobradas'],['raffles_collected','Rifas cobradas']];
  const animals = new Map();
  for (const lot of data.lots) {
    const available = Number(lot.remaining);
    if (available > 0) animals.set(lot.species, (animals.get(lot.species) ?? 0) + available);
  }
  const availability = [...animals].sort(([left],[right]) => left.localeCompare(right,'es-AR'));
  const metric = (label, value, detail, tone = '') =>
    `<article class="metric ${tone}"><p>${label}</p><strong>${value}</strong><small>${detail}</small></article>`;
  return heading('Tablero', dateText(month.month), button('+ Registrar compra', 'createLot', '', true)) +
    `<div class="metrics dashboard-metrics">
      <article class="metric dashboard-cash">
        <p>Saldo total de Caja</p><strong>${money.format(data.cash_total)}</strong>
      </article>
      <article class="metric featured metric-breakdown">
        <p>Gastos del mes</p><strong>${money.format(total)}</strong>
        <ul class="metric-list">${expenseCategories.map(([key,label]) =>
          `<li><span>${label}</span><strong>${money.format(month[key])}</strong></li>`).join('')}</ul>
      </article>
      ${metric('Forraje utilizado', kg(month.kg), 'Consumo registrado este mes')}
      <article class="metric animal-availability"><p>Animales disponibles</p>
        ${availability.length ? `<ul class="metric-list">${availability.map(([species,quantity]) =>
          `<li><span>${escape(species)}</span><strong>${units.format(quantity)}</strong></li>`).join('')}</ul>`
          : '<small>Sin animales disponibles.</small>'}
      </article>
    </div>
    <div class="charts dashboard-charts">
      <article class="panel"><h2>Gastos e ingresos</h2><div class="legend">
        <span><i class="key" aria-hidden="true"></i>Gastos totales</span>
        <span><i class="key gold" aria-hidden="true"></i>Cobros de ventas y rifas</span></div>
        <canvas id="money-chart" aria-hidden="true"></canvas>
        <p class="dashboard-difference" data-tone="${monthlyDifference(month) < 0 ? 'negative' : 'positive'}">
          <span>Diferencia del mes</span><strong>${money.format(monthlyDifference(month))}</strong></p>
        <details><summary>Ver importes por mes</summary>${table(['Mes', ...expenseCategories.map(([,label]) => label),
          'Gastos', ...receiptCategories.map(([,label]) => label), 'Ingresos', 'Diferencia'], data.months.map((entry) => [
          dateText(entry.month), ...expenseCategories.map(([key]) => money.format(entry[key])),
          money.format(monthlyExpenses(entry)), ...receiptCategories.map(([key]) => money.format(entry[key])),
          money.format(monthlyReceipts(entry)), money.format(monthlyDifference(entry)),
        ]), '')}</details>
      </article>
      <article class="panel"><h2>Consumo de forraje</h2><div class="legend"><span><i class="key" aria-hidden="true"></i>Kilos utilizados</span></div>
        <canvas id="feed-chart" aria-hidden="true"></canvas>
        <details><summary>Ver kilos por mes</summary>${table(['Mes', 'Consumo'], data.months.map((entry) => [
          dateText(entry.month), kg(entry.kg)
        ]), '')}</details>
      </article>
    </div>
    <section class="inventory-alerts"><header><h2>Alertas de stock</h2>${button('Ver forraje', 'goForage')}</header>
      ${alerts.length ? `<div class="alert-grid">${alerts.map((item) => `<article class="alert-card">
        <span class="badge alert">Stock bajo</span><h3>${escape(item.name)}</h3>
        <p><strong>${kg(item.stock)}</strong> disponibles · Mínimo ${kg(item.minimum)}</p>
        <div class="actions">${button('Cargar compra', 'purchase', item.id)}${button('Ver detalle', 'feedPurchases', item.id)}</div></article>`).join('')}</div>`
        : empty(data.forage.length ? 'El forraje está por encima de su stock mínimo.' : 'Cargá forraje para activar las alertas de stock.')}
    </section>`;
}

function animals(data) {
  const individual = new Map();
  for (const item of data.individualFeed) {
    const id = Number(item.lot_id);
    if (!individual.has(id)) individual.set(id, []);
    individual.get(id).push(item);
  }
  return heading('Animales', 'Compras, alimentación y ventas por lote.', button('+ Nuevo lote', 'createLot', '', true)) +
    (data.lots.length ? `<div class="lot-grid">${data.lots.map((lot) => `<article class="panel lot">
      ${lot.has_photo ? `<img class="lot-photo" src="/api?action=photo&id=${lot.id}" alt="Foto de ${escape(lot.name)}" loading="lazy">` : ''}
      <div class="lot-body"><header><div><span class="species">${escape(lot.species)}</span><h2>${escape(lot.name)}</h2></div><span class="badge">${units.format(lot.remaining)} disponibles</span></header>
      <p class="muted">Compra del ${dateText(lot.purchased_on)} · ${units.format(lot.quantity)} animales</p>
      ${lot.created_by ? `<p class="muted">Registrado por ${escape(lot.created_by)}</p>` : ''}
      ${lot.details ? `<p class="lot-details">${escape(lot.details)}</p>` : ''}
      <dl>
        <div><dt>Costo de compra del lote</dt><dd>${money.format(lot.purchase_total)}</dd></div>
        ${lot.fixed_purchase_total !== null ? '<div><dt>Modalidad de compra</dt><dd>Por lote</dd></div>'
          : lot.purchase_weight_kg ? `<div><dt>Pesaje registrado en la compra</dt><dd>${kg(lot.purchase_weight_kg)} · ${money.format(lot.purchase_price_per_kg)}/kg</dd></div>`
            : `<div><dt>Precio de compra por unidad</dt><dd>${money.format(lot.purchase_price)}</dd></div>`}
        ${lot.funding_partners ? `<div><dt>Aportes directos</dt><dd>${fundingDetails(lot.funding_partners)}</dd></div>` : ''}
        <div><dt>Forraje del lote</dt><dd>${kg(lot.feed_kg)}</dd></div>
        <div><dt>Promedio por animal comprado</dt><dd>${kg(Number(lot.feed_kg) / Number(lot.quantity))}</dd></div>
        <div><dt>Costo de forraje del lote</dt><dd>${money.format(lot.feed_cost)}</dd></div>
        <div><dt>Ingresos por ventas</dt><dd>${money.format(lot.revenue)}</dd></div>
      </dl>
      ${individual.has(Number(lot.id)) ? `<details><summary>Ver consumos individuales</summary>
        ${table(['Animal', 'Forraje asignado', 'Costo'], individual.get(Number(lot.id)).map((item) => [
          'N.º ' + units.format(item.animal_number), kg(item.kg), money.format(item.cost),
        ]), '')}</details>` : ''}
      <div class="actions">${button('Editar', 'updateLot', lot.id)}
      ${data.forage.length ? button('Cargar consumo', 'consumption', lot.id) : ''}
      ${Number(lot.remaining) ? button('Reservar animal', 'reserveFromLot', lot.id, true) : ''}</div></div></article>`).join('')}</div>`
      : empty('Todavía no hay lotes. Cargá la primera compra de animales.'));
}

function forage(data) {
  return heading('Alimentos', 'Balanceados y forraje comprados por kilo o por bolsa de 25 kg.', button('+ Nuevo alimento', 'createForage', '', true)) +
    table(['Alimento', 'Stock', 'Mínimo', 'Última compra por kg', 'Estado', 'Acciones'], data.forage.map((item) => [
      `<strong>${escape(item.name)}</strong>`, kg(item.stock), kg(item.minimum), money.format(item.purchase_price),
      lowStock(item) ? '<span class="badge alert">Stock bajo</span>' : '<span class="badge">Disponible</span>',
      `<div class="actions">${button('Cambiar mínimo', 'updateMinimum', item.id)}${button('Cargar compra', 'purchase', item.id, true)}
        ${button('Ver detalle', 'feedPurchases', item.id)}</div>`,
    ]), 'Cargá un forraje para registrar su stock inicial y su precio.', 'feed-records');
}

let feedDetailRequest = 0;
async function openFeedPurchases(id) {
  const request = ++feedDetailRequest;
  const dialog = $('#feed-purchases');
  const title = $('#feed-purchases-title');
  const body = $('#feed-purchases-content');
  title.textContent = 'Compras del alimento';
  body.textContent = 'Cargando compras…';
  dialog.showModal();
  try {
    const {name,purchases} = await api('feedPurchases',null,{id});
    if (request !== feedDetailRequest || !dialog.open) return;
    title.textContent = 'Compras de ' + name;
    body.innerHTML = table(['Fecha','Cantidad','Precio','Total','Medio de pago y aportes','Registrado por'], purchases.map((purchase) => [
      dateText(purchase.date),
      purchase.purchase_unit === 'bag' ? `${units.format(purchase.units)} bolsas · ${kg(purchase.kilograms)}` : kg(purchase.kilograms),
      `${money.format(purchase.unit_price)} por ${purchase.purchase_unit === 'bag' ? 'bolsa' : 'kg'}`,
      `<strong>${money.format(purchase.total)}</strong>`,
      purchase.contributors.length ? `<strong>Aporte de socios</strong><br>${purchase.contributors.map((item) =>
        `${escape(item.name)} · ${money.format(item.amount)}`).join('<br>')}` :
        (accountNames[purchase.account] ?? 'Sin medio registrado'),
      escape(purchase.actor || 'Sin registro'),
    ]), 'Todavía no hay compras registradas para este alimento.');
  } catch (error) {
    if (request === feedDetailRequest && dialog.open) body.textContent = error.message;
  }
}

function animalSales() {
  const statusOf = (sale) => sale.cancelled ? 'cancelled' : sale.status;
  const statuses = {...saleStatuses,cancelled: 'Cancelada'};
  const sales = state.animalSales?.filter((sale) => !state.saleFilter || statusOf(sale) === state.saleFilter);
  return heading('Reservas y ventas', 'Entregas faenadas, pesaje final y cobros por animal.', button('+ Nueva reserva', 'createReservation', '', true)) +
    (sales === undefined ? button('Cargar reservas', 'refresh') :
      `<label class="sale-filter">Filtrar por estado<select id="sale-filter"><option value="">Todos</option>
        ${Object.entries(statuses).map(([value,label]) => `<option value="${value}" ${selected(state.saleFilter,value)}>${label}</option>`).join('')}
      </select></label>` +
      (sales.length ? `<div class="sale-grid">${sales.map((sale) => `<article class="panel sale-card">
        <header class="sale-card-header">
          <div>${sale.customer ? '<p class="muted">Cliente</p>' : ''}<h2>${escape(sale.customer || sale.species)}</h2>
            ${sale.customer ? `<p class="muted">${escape(sale.species)}</p>` : ''}
            ${sale.lot ? `<p class="muted">${escape(sale.lot)}</p>` : ''}</div>
          <span class="sale-state" data-status="${statusOf(sale)}">${statuses[statusOf(sale)]}</span>
        </header>
        <dl>
          <div><dt>${sale.customer ? 'Entrega acordada' : 'Fecha de entrega'}</dt><dd>${dateText(sale.delivered_on)}</dd></div>
          ${sale.delivered_at ? `<div><dt>Entregado el</dt><dd>${dateText(sale.delivered_at)}</dd></div>` : ''}
          <div><dt>${Number(sale.weight_kg) ? 'Peso faenado real' : 'Peso faenado estimado'}</dt>
            <dd>${Number(sale.weight_kg) ? kg(sale.weight_kg) : sale.estimated_weight_kg ? kg(sale.estimated_weight_kg) : 'Por pesar'}</dd></div>
          <div><dt>Precio por kg</dt><dd>${money.format(sale.price_per_kg)}</dd></div>
          ${sale.account ? `<div><dt>Cobro</dt><dd>${accountNames[sale.account]} · ${dateText(sale.paid_on)}</dd></div>` : ''}
          ${sale.created_by ? `<div><dt>Registrado por</dt><dd>${escape(sale.created_by)}</dd></div>` : ''}
          ${sale.delivered_by ? `<div><dt>Entregado por</dt><dd>${escape(sale.delivered_by)}</dd></div>` : ''}
          ${sale.paid_by ? `<div><dt>Cobrado por</dt><dd>${escape(sale.paid_by)}</dd></div>` : ''}
        </dl>
        <label class="sale-seller">Vendedor<select data-seller-sale="${sale.id}" aria-label="Vendedor de ${escape(sale.customer || sale.species)}">
          ${sellerOptions(sale.seller_id, sale.seller)}</select></label>
        ${Number(sale.weight_kg) ? `<p class="sale-total"><span>${sale.status === 'paid' ? 'Total cobrado' : 'Total a cobrar'}</span><strong>${money.format(sale.total)}</strong></p>` : ''}
        ${!Number(sale.weight_kg) && sale.estimated_total !== null ? `<p class="sale-total"><span>Total estimado</span><strong>${money.format(sale.estimated_total)}</strong></p>` : ''}
        ${sale.cancelled ? '' : sale.status === 'delivered' ? `<div class="actions sale-actions">${button('Registrar cobro', 'collectSale', sale.id, true)}</div>`
          : sale.status === 'pending' ? `<div class="actions sale-actions">${button('Registrar entrega', 'deliverSale', sale.id, true)}
            ${sale.customer ? button('Reprogramar', 'rescheduleReservation', sale.id) + button('Cancelar reserva', 'cancelReservation', sale.id) : ''}</div>` : ''}
        <div class="actions sale-management">${button('Editar','editFarmSale',sale.id)}
          ${button('Duplicar','duplicateFarmSale',sale.id)}${button('Eliminar','deleteFarmSale',sale.id)}</div>
      </article>`).join('')}</div>` : empty(state.saleFilter ? 'No hay ventas con este estado.' : 'Todavía no hay reservas o ventas registradas.')));
}

function cash() {
  const data = state.cash;
  const names = {animal:'Compra de animales',feed:'Compra de alimentos',expense:'Gasto general',sale:'Cobro de venta',
    contribution:'Aporte',transfer:'Transferencia',raffle:'Cobro de rifa',adjustment:'Ajuste manual'};
  return heading('Caja', 'Saldos y movimientos de efectivo y Mercado Pago.', `<div class="actions">
    ${state.session.user.admin ? button('Saldos iniciales', 'saveOpening') : ''}
    ${button('Ajustar saldo','cashAdjustment')}
    ${button('Transferir entre cuentas', 'cashTransfer')}${button('+ Registrar gasto', 'createExpense', '', true)}</div>`) +
    (data === null ? button('Cargar caja', 'refresh') : `<div class="metrics cash-metrics">
      ${Object.entries(data.balances).map(([account, balance]) => `<article class="metric featured"><p>${accountNames[account]}</p>
        <strong>${money.format(balance)}</strong><small>Saldo registrado</small></article>`).join('')}
      </div><div class="history">
      <section class="panel"><h2>Gastos generales</h2>
      ${table(['Fecha','Quién hizo el gasto','Registrado por','Monto','Motivo','Medio de pago'], data.expenses.map((expense) => [
        dateText(expense.date), escape(expense.spender || 'Sin registro'), escape(expense.actor || 'Sin registro'),
        money.format(expense.amount), escape(expense.description),
        expense.account === 'partner' ? `<strong>Aporte de socios</strong><br>${fundingDetails(expense.funding_partners)}` :
          accountNames[expense.account],
      ]), 'Todavía no hay gastos generales registrados.')}</section>
      <section class="panel"><h2>Movimientos de caja</h2>
      ${table(['Fecha','Cuenta','Tipo','Detalle','Importe','Usuario'], data.movements.map((item) => [
        dateText(item.movement_on), accountNames[item.account], names[item.kind], escape(item.description), money.format(item.amount),
        escape(item.actor || 'Sin registro'),
      ]), 'Todavía no hay movimientos de caja.')}</section></div>`);
}

const ticketNumber = (number) => String(number).padStart(2,'0');
function raffles() {
  return heading('Rifas y sorteos', 'Reservas de números y cobros de cada sorteo.', button('+ Nueva rifa', 'createRaffle', '', true)) +
    (state.raffles === null ? button('Cargar rifas','refresh') :
      state.raffles.length ? `<div class="sale-grid">${state.raffles.map((raffle) => `<button type="button"
        class="panel raffle-card" data-action="openRaffle" data-id="${raffle.id}">
        <span class="raffle-name">${escape(raffle.name)}</span>
        <span>Sorteo del ${dateText(raffle.draw_on)} · ${money.format(raffle.ticket_price)} por número</span>
        <span>${100 - Number(raffle.reserved)} libres · ${Number(raffle.reserved) - Number(raffle.paid)} pendientes · ${raffle.paid} cobrados</span>
        <strong class="sale-total"><span>Total cobrado</span>${money.format(raffle.collected)}</strong>
      </button>`).join('')}</div>` : empty('Todavía no hay rifas registradas.'));
}

let raffleRequest = 0;
async function loadRaffle(id, message = '') {
  const request = ++raffleRequest;
  const dialog = $('#raffle-dialog');
  const title = $('#raffle-title');
  const status = $('#raffle-status');
  if (!dialog.open) {
    state.raffle = null;
    title.textContent = 'Números de la rifa';
    status.textContent = 'Cargando números…';
    $('#raffle-content').replaceChildren();
    dialog.showModal();
  }
  try {
    const detail = await api('raffle',null,{id});
    if (request !== raffleRequest || !dialog.open) return;
    state.raffle = detail;
    title.textContent = detail.raffle.name;
    $('#raffle-content').innerHTML = `<p class="raffle-meta">Sorteo del ${dateText(detail.raffle.draw_on)} ·
      ${money.format(detail.raffle.ticket_price)} por número</p>
      <div class="raffle-numbers">${detail.tickets.map((ticket) => {
        const paid = Boolean(ticket.paid_account);
        const reserved = ticket.seller_id !== null;
        const tone = paid ? 'paid' : reserved ? 'pending' : 'free';
        const label = paid ? 'Cobrado' : reserved ? 'Pendiente' : 'Libre';
        const content = `<strong>${ticketNumber(ticket.number)}</strong>
          <span>${label}</span>${reserved ? `<span class="raffle-buyer">${escape(ticket.first_name)} ${escape(ticket.last_name)}</span>
            <small>Vendió ${escape(ticket.seller)}${paid ? ' · ' + accountNames[ticket.paid_account] : ''}</small>` : ''}`;
        return paid ? `<div class="raffle-ticket" data-status="${tone}">${content}</div>` :
          `<button type="button" class="raffle-ticket" data-status="${tone}" data-ticket-id="${ticket.id}">${content}</button>`;
      }).join('')}</div>`;
    status.textContent = message;
  } catch (error) {
    if (request === raffleRequest && dialog.open) status.textContent = error.message;
  }
}

function activity() {
  const data = state.activity;
  return heading('Actividad', state.session.user.admin ? 'Operaciones registradas por usuario.' : 'Tus operaciones registradas.') +
    (data === null ? button('Cargar actividad','refresh') : `
      ${state.session.user.admin ? `<label class="sale-filter">Usuario<select id="activity-user"><option value="">Todos</option>
        ${data.users.map(({username}) => `<option value="${escape(username)}" ${selected(state.activityActor,username)}>${escape(username)}</option>`).join('')}
      </select></label>` : ''}
      ${table(['Fecha y hora', 'Usuario', 'Acción', 'Detalle'], data.events.map((item) => [
        dateTimeText(item.happened_at), escape(item.actor), escape(activityNames[item.action] ?? item.action), escape(item.detail || '—'),
      ]), 'Todavía no hay actividad para mostrar.')}
      <div class="actions sale-actions">${state.activityBefore ? button('Volver a las más recientes','activityLatest') : ''}
        ${data.next ? button('Ver anteriores','activityOlder') : ''}</div>`);
}

function users() {
  const accounts = (state.activity?.users ?? []).filter((item) => !item.deleted_at);
  return heading('Usuarios', 'Administrá las cuentas y los permisos de acceso.', button('+ Nuevo usuario', 'createUser', '', true)) +
    table(['Usuario', 'Rol', 'Acciones'], accounts.map((item) => [
      `<strong>${escape(item.username)}</strong>${item.id === state.session.user.id ? ' · Tu cuenta' : ''}`,
      Number(item.is_admin) ? '<span class="badge">Administrador</span>' : 'Operador',
      `<div class="actions">${button('Editar','updateUser',item.id)}
        ${button('Cambiar contraseña','resetUserPassword',item.id)}
        ${item.id === state.session.user.id ? '' : button('Eliminar','deleteUser',item.id)}</div>`,
    ]), 'Cargando usuarios…');
}

function history(data) {
  return heading('Movimientos', 'Hasta 30 movimientos recientes de cada registro.') +
    `<div class="history"><section><h2>Reporte mensual de compras de animales</h2>
      ${table(['Mes','Total de compras'], [...data.months].reverse().map((month) =>
        [dateText(month.month),money.format(month.animals)]), '')}</section>
      <section><h2>Compras y consumos de forraje</h2>
      ${table(['Fecha', 'Movimiento', 'Forraje', 'Lote', 'Animal', 'Cantidad', 'Costo total', 'Aportes de socios', 'Usuario'], data.movements.map((item) => [
        dateText(item.date), item.kind === 'purchase' ? 'Compra' : 'Consumo', escape(item.forage),
        escape(item.lot || '—'), item.animal_number ? units.format(item.animal_number) : '—',
        item.purchase_unit === 'bag' ? `${units.format(item.purchased_quantity)} bolsas · ${kg(item.quantity)}` : kg(item.quantity),
        money.format(item.quantity * item.unit_cost),
        item.funding_partners ? fundingDetails(item.funding_partners) : '—',
        escape(item.actor || 'Sin registro'),
      ]), 'Todavía no hay movimientos de forraje.')}</section>
      <section><h2>Ventas de animales</h2>${table(['Fecha', 'Lote', 'Animales', 'Precio unitario', 'Ingreso total'], data.sales.map((item) => [
        dateText(item.date), escape(item.lot), units.format(item.quantity), money.format(item.unit_price),
        money.format(item.quantity * item.unit_price),
      ]), 'Todavía no hay ventas registradas.')}</section></div>`;
}

function contributions() {
  const actions = state.settings.partners.some(({active}) => Number(active))
    ? button('+ Registrar aporte', 'createContribution', '', true)
    : button('Configurar socios', 'goSettings');
  const total = state.report.reduce((sum, row) => sum + Math.round(Number(row.amount) * 100), 0) / 100;
  const csv = '/api?' + new URLSearchParams({action:'contributionsCsv', month:state.month});
  return heading('Aportes', 'Historial de aportes de socios e informe mensual.', actions) +
    `<div class="panel report-panel"><h2>Informe mensual</h2>
      <div class="report-controls">
        <form id="report-month-form" class="actions">
          <label>Mes del informe<input id="report-month" type="text" inputmode="numeric" maxlength="7" placeholder="MM/AAAA"
            value="${dateText(state.month)}" required></label>
          <button type="submit" class="secondary">Ver mes</button>
        </form>
        <div><span class="muted">Total aportado</span><strong class="report-total">${money.format(total)}</strong></div>
        <a class="secondary" href="${escape(csv)}" download>Descargar CSV</a>
      </div>
      ${table(['Fecha', 'Socio', 'Monto', 'Motivo'], state.report.map((row) => [
        dateText(row.date), escape(row.partner), money.format(row.amount), escape(row.reason),
      ]), 'No hay aportes registrados para este mes.')}
    </div>`;
}

const selected = (value, target) => value === target ? 'selected' : '';
const checked = (value) => value ? 'checked' : '';

function settings() {
  const admin = state.session.user.admin;
  const {theme, partners, species, mail, telegram} = state.settings;
  const encryption = mail?.encryption ?? 'tls';
  return heading('Configuración', 'Preferencias de la granja y notificaciones.') +
    `<div class="settings-grid">
      <section class="panel"><h2>Apariencia</h2>
        <form id="theme-form" class="settings-form">
          <label>Tema<select name="theme">
            <option value="light" ${selected(theme, 'light')}>Claro</option>
            <option value="dark" ${selected(theme, 'dark')}>Oscuro</option>
          </select></label>
          <button type="submit" class="primary">Guardar tema</button>
        </form>
      </section>
      ${admin ? `<section class="panel logo-panel"><h2>Logo de la granja</h2>
        <form id="logo-form" class="settings-form">
          <div class="logo-preview">
            <img id="logo-preview" alt="Vista previa del logo" ${state.settings.hasLogo ? 'src="' + logoURL + '"' : 'hidden'}>
            <span class="brand-mark" aria-hidden="true" ${state.settings.hasLogo ? 'hidden' : ''}>✦</span>
          </div>
          <label>Imagen del logo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>
          <p class="integration-help">JPEG, PNG o WebP de hasta 5 MB. Se verá en el acceso y el menú web de todos los usuarios.</p>
          <div class="actions">
            <button class="primary" type="submit">Guardar logo</button>
            ${state.settings.hasLogo ? '<button class="secondary" type="submit" value="reset" formnovalidate>Restaurar original</button>' : ''}
          </div>
        </form>
      </section>` : ''}
      <section class="panel"><header class="panel-heading"><h2>Socios</h2>${admin ? button('+ Nuevo socio', 'savePartner') : ''}</header>
        ${table(admin ? ['Socio', 'Estado', 'Acciones'] : ['Socio', 'Estado'], partners.map((partner) => [
          escape(partner.name), Number(partner.active) ? '<span class="badge">Activo</span>' : 'Inactivo',
          ...(admin ? [button('Editar', 'savePartner', partner.id)] : []),
        ]), 'Todavía no hay socios registrados.')}
      </section>
      <section class="panel catalog-panel"><header class="panel-heading"><h2>Especies de animales</h2>
        ${admin ? button('+ Nueva especie', 'saveSpecies') : ''}</header>
        ${table(admin ? ['Especie', 'Estado', 'Acciones'] : ['Especie', 'Estado'], species.map((item) => [
          escape(item.name), Number(item.active) ? '<span class="badge">Activa</span>' : 'Inactiva',
          ...(admin ? [`<div class="actions">${button('Editar', 'saveSpecies', item.id)}
            ${button('Eliminar', 'deleteSpecies', item.id)}</div>`] : []),
        ]), 'Todavía no hay especies en el catálogo.')}
      </section>
      ${admin ? `<section class="panel mail-panel"><h2>Servidor SMTP y destinatarios</h2>
        <form id="smtp-form" class="settings-form">
          <div class="fields">
            ${input('Servidor SMTP', 'host', 'text', 'maxlength="253" placeholder="smtp.ejemplo.com"', mail?.host)}
            ${input('Puerto', 'port', 'number', 'min="1" max="65535" step="1"', mail?.port ?? 587)}
            <label>Conexión<select name="encryption">
              <option value="tls" ${selected(encryption,'tls')}>STARTTLS</option>
              <option value="ssl" ${selected(encryption,'ssl')}>TLS implícito</option>
              <option value="none" ${selected(encryption,'none')}>Sin cifrado</option>
            </select></label>
            ${input('Correo remitente', 'sender', 'email', 'maxlength="254"', mail?.sender)}
            <label>Usuario SMTP (opcional)<input name="smtp_username" maxlength="254" autocomplete="off" value="${escape(mail?.username)}"></label>
            <label>Contraseña SMTP<input name="smtp_password" type="password" maxlength="1024" autocomplete="new-password"
              placeholder="${Number(mail?.has_password) ? 'Dejá en blanco para conservarla' : 'Si el servidor requiere autenticación'}"></label>
          </div>
          <fieldset>
            <legend>Correos para notificaciones</legend>
            <div class="fields">${Array.from({length:5}, (_, index) => `<label>Destinatario ${index + 1}
              <input type="email" name="recipient_${index + 1}" maxlength="254" value="${escape(mail?.recipients[index])}"></label>`).join('')}</div>
          </fieldset>
          <label class="check"><input type="checkbox" name="stock_alerts" value="1" ${checked(Number(mail?.stock_alerts))}> Enviar correo cuando un consumo deje el stock en el mínimo o por debajo</label>
          <div class="actions"><button type="submit" class="primary">Guardar SMTP</button>
            ${mail ? button('Enviar correo de prueba', 'testSMTP') : ''}</div>
        </form>
      </section>
      <section class="panel mail-panel"><h2>Telegram</h2>
        <p class="integration-help">Creá un bot con <a href="https://t.me/BotFather" target="_blank" rel="noopener">BotFather</a>.
          Mandale <code>/start</code> en privado o agregalo al grupo y escribí un comando dirigido al bot.</p>
        <form id="telegram-form" class="settings-form">
          <div class="fields">
            <label>Token del bot<input name="bot_token" type="password" maxlength="150" autocomplete="new-password"
              placeholder="${telegram ? 'Dejá en blanco para conservarlo' : 'Token de BotFather'}" ${telegram ? '' : 'required'}></label>
            ${input('ID del chat', 'chat_id', 'text', 'maxlength="17" placeholder="Ej. -1001234567890"', telegram?.chat_id)}
          </div>
          <div class="actions">${button('Buscar chats recientes', 'findTelegramChats')}</div>
          <p class="status" id="telegram-chats-status" role="status"></p>
          <label id="telegram-chats-field" hidden>Seleccionar chat encontrado<select id="telegram-chats"></select></label>
          <label class="check"><input type="checkbox" name="stock_alerts" value="1" ${checked(Number(telegram?.stock_alerts))}>
            Enviar alertas de stock bajo por Telegram</label>
          <div class="actions"><button type="submit" class="primary">Guardar Telegram</button>
            ${telegram ? button('Enviar mensaje de prueba', 'testTelegram') : ''}</div>
        </form>
      </section>` : ''}
    </div>`;
}

function chart(canvas, months, series, formatter) {
  const width = canvas.clientWidth;
  const height = canvas.clientHeight;
  if (!width || !height) return;
  const ratio = window.devicePixelRatio || 1;
  canvas.width = width * ratio;
  canvas.height = height * ratio;
  const ctx = canvas.getContext('2d');
  ctx.scale(ratio, ratio);
  ctx.font = '11px system-ui';
  const values = series.flatMap((item) => item.values);
  const max = Math.max(1, ...values);
  const min = Math.min(0, ...values);
  const colors = getComputedStyle(document.documentElement);
  const axis = Math.max(44, ctx.measureText(formatter(max)).width + 10, ctx.measureText(formatter(min)).width + 10);
  const bottom = height - 22;
  const plot = bottom - 14;
  const scale = plot / (max - min);
  const zero = bottom + min * scale;
  for (let step = 0; step <= 4; step++) {
    const y = bottom - step * plot / 4;
    ctx.strokeStyle = colors.getPropertyValue('--border').trim();
    ctx.beginPath();
    ctx.moveTo(axis, y);
    ctx.lineTo(width, y);
    ctx.stroke();
    ctx.fillStyle = colors.getPropertyValue('--muted').trim();
    ctx.textAlign = 'right';
    ctx.fillText(formatter(min + (max - min) * step / 4), axis - 7, y + 3);
  }
  const column = (width - axis) / months.length;
  const bar = Math.min(28, column / (series.length + 1.2));
  months.forEach((item, index) => {
    const center = axis + column * (index + 0.5);
    series.forEach(({values, color}, group) => {
      const barHeight = values[index] * scale;
      ctx.fillStyle = color;
      ctx.fillRect(center + (group - series.length / 2) * bar + 1, zero - Math.max(0,barHeight), bar - 2, Math.abs(barHeight));
    });
    ctx.textAlign = 'center';
    ctx.fillStyle = colors.getPropertyValue('--muted').trim();
    const label = column < 50 ? item.month.slice(-2) : dateText(item.month);
    if (column >= 23 || index % 2 === 0) {
      ctx.fillText(label, center, height - 5, Math.max(1, column - 2));
    }
  });
}

function drawCharts() {
  if (!$('#money-chart')) return;
  const months = state.data.months;
  const compact = new Intl.NumberFormat('es-AR', {notation: 'compact', maximumFractionDigits: 1});
  const compactMoney = new Intl.NumberFormat('es-AR', {
    style: 'currency', currency: 'ARS', notation: 'compact', maximumFractionDigits: 1,
  });
  chart($('#money-chart'), months, [
    { color: '#478162', values: months.map(monthlyExpenses) },
    { color: '#c78f3e', values: months.map(monthlyReceipts) },
  ], (value) => compactMoney.format(value));
  chart($('#feed-chart'), months, [{ color: '#478162', values: months.map((item) => Number(item.kg)) }],
    (value) => compact.format(value));
}

function render() {
  document.querySelectorAll('[data-view]').forEach((nav) => {
    if (nav.dataset.view === state.view) nav.setAttribute('aria-current', 'page');
    else nav.removeAttribute('aria-current');
  });
  const views = {dashboard, animals, animalSales, cash, raffles, forage, history, activity, contributions, settings, users};
  $('#content').innerHTML = views[state.view](state.data);
  drawCharts();
}

const input = (label, name, type, attributes = '', value = '') =>
  `<label>${label}<input name="${name}" type="${type}" ${attributes} value="${escape(value)}" required></label>`;
const dateInput = (label, name, value, max, min = '1000-01-01') =>
  input(label,name,'text',`inputmode="numeric" placeholder="DD/MM/AAAA" maxlength="10"
    data-date-min="${min}" data-date-max="${max}"`,dateText(value));
const numeric = (label, name, step, min, value) =>
  input(label, name, 'number', `step="${step}" min="${min}" max="${step === '1' ? '99999999' : '99999999.999'}"`, value);
const price = (label, name, value) => numeric(label, name, '0.01', '0', value);
const photoField = '<label class="wide">Foto (JPEG, PNG o WebP, hasta 5 MB)<input name="photo" type="file" accept="image/jpeg,image/png,image/webp"></label>';

function openEditor(action, id) {
  const {lots, forage, today} = state.data;
  const lot = lots.find((item) => Number(item.id) === id);
  const sale = action === 'createReservation' ? undefined : state.animalSales?.find((item) => Number(item.id) === id);
  const feed = forage.find((item) => Number(item.id) === id);
  const date = (label, min = '1000-01-01') => dateInput(label,'date',today,today,min);
  const catalog = state.settings.species;
  const activeSpecies = catalog.filter((item) => Number(item.active));
  const speciesOptions = (current) => {
    const options = [...activeSpecies];
    if (current && !options.some(({name}) => name === current)) options.unshift({name: current, active: false});
    return options.map(({name, active}) =>
      `<option value="${escape(name)}" ${selected(current, name)}>${escape(name)}${Number(active) ? '' : ' (actual)'}</option>`).join('');
  };
  const lotFields = (item) => input('Nombre del lote', 'name', 'text', 'maxlength="100"', item?.name) +
    `<label>Especie<select name="species" required><option value="">Seleccionar</option>
      ${speciesOptions(item?.species)}</select></label>` +
    `<label class="wide">Detalles<textarea name="details" maxlength="2000" rows="3">${escape(item?.details)}</textarea></label>`;
  const hidden = (name, value) => `<input type="hidden" name="${name}" value="${value}">`;
  const feedUnits = '<label>Presentación<select name="purchase_unit"><option value="kg">Por kilo</option><option value="bag">Bolsa de 25 kg</option></select></label>';
  const saleSpecies = (current) => `<label>Especie<select name="species" required><option value="">Seleccionar</option>
    ${speciesOptions(current)}</select></label>`;
  const saleLot = '<label class="wide">Lote de origen (opcional)<select name="lot_id"><option value="">Sin asociar a un lote</option></select></label>';
  const salePrice = (value, reservation = true) => input('Precio por kg ($)', 'price_per_kg', 'number',
    `min="${reservation ? '0' : '0.01'}" max="99999999.99" step="0.01"`, value);
  const saleEstimate = (weight) => `<label>Peso faenado estimado (kg)<input name="estimated_weight_kg" type="number"
    min="0.001" max="99999999.999" step="0.001" value="${escape(weight)}"></label>
    <p id="reservation-estimate" class="wide sale-total" aria-live="polite" hidden></p>`;
  let title;
  let fields;
  switch (action) {
    case 'createRaffle':
      title = 'Nueva rifa o sorteo';
      fields = input('Nombre de la rifa','name','text','maxlength="120"') +
        dateInput('Fecha del sorteo','date',today,'9999-12-31') +
        input('Precio por número ($)','ticket_price','number','min="0" max="99999999.99" step="0.01"');
      break;
    case 'saveRaffleTicket': {
      const ticket = state.raffle?.tickets.find((item) => Number(item.id) === id);
      if (!ticket || ticket.paid_account) return;
      title = `Número ${ticketNumber(ticket.number)} · ${money.format(state.raffle.raffle.ticket_price)}`;
      fields = hidden('ticket_id',id) + hidden('ticket_revision',ticket.revision) +
        input('Nombre','first_name','text','maxlength="80"',ticket.first_name) +
        input('Apellido','last_name','text','maxlength="80"',ticket.last_name) +
        `<label>Vendedor<select name="seller_id" required>${sellerOptions(ticket.seller_id ??
          state.settings.sellers.find((user) => user.username === state.session.user.name)?.id)}</select></label>
        <label>Estado y forma de pago<select name="account" required>
          <option value="pending">Pendiente de pago</option><option value="cash">Cobrado en efectivo</option>
          <option value="mp">Cobrado en Mercado Pago</option></select></label>`;
      break;
    }
    case 'createLot':
      if (!activeSpecies.length) {
        state.view = 'settings';
        $('#app-status').textContent = state.session.user.admin
          ? 'Agregá o activá una especie antes de registrar una compra.'
          : 'Pedile al administrador que habilite una especie para registrar la compra.';
        render();
        return;
      }
      title = 'Nueva compra de animales';
      fields = lotFields() + date('Fecha de compra') + numeric('Cantidad adquirida', 'quantity', '1', '1') +
        '<label>Modalidad de compra<select name="purchase_mode"><option value="unit">Por unidad</option><option value="lot">Por lote</option></select></label>' +
        '<label><span id="lot-purchase-price-label">Precio por unidad ($)</span><input name="purchase_price" type="number" min="0" max="99999999.99" step="0.01" required></label>' +
        accountField('Medio de pago',false,true) + partnerFundingFields() +
        hidden('sale_price', 0) + photoField;
      break;
    case 'updateLot':
      title = 'Editar lote';
      fields = hidden('lot_id', id) + lotFields(lot) + hidden('sale_price', lot.sale_price) + photoField;
      break;
    case 'createForage':
      title = 'Nuevo alimento';
      fields = input('Nombre del alimento', 'name', 'text', 'maxlength="100"') +
        date('Fecha del stock inicial') + feedUnits + numeric('Cantidad inicial', 'quantity', '0.001', '0', 0) +
        numeric('Stock mínimo (kg)', 'minimum', '0.001', '0') + price('Precio por kilo o bolsa ($)', 'purchase_price', 0) +
        accountField('Medio de pago (opcional)',true,true) + partnerFundingFields();
      break;
    case 'updateMinimum':
      title = 'Stock mínimo · ' + feed.name;
      fields = hidden('forage_id', id) + numeric('Stock mínimo (kg)', 'minimum', '0.001', '0', feed.minimum);
      break;
    case 'purchase':
      title = 'Compra de alimento · ' + feed.name;
      fields = hidden('forage_id', id) + date('Fecha de compra') + feedUnits + numeric('Cantidad comprada', 'quantity', '0.001', '0.001') +
        numeric('Precio por kilo o bolsa ($)', 'purchase_price', '0.01', '0.01') +
        accountField('Medio de pago',false,true) + partnerFundingFields();
      break;
    case 'consumption':
      title = 'Consumo de forraje · ' + lot.name;
      fields = hidden('lot_id', id) + `<label>Forraje<select name="forage_id" required><option value="">Seleccionar</option>
        ${forage.map((item) => `<option value="${item.id}" ${Number(item.stock) === 0 ? 'disabled' : ''}>${escape(item.name)} · ${kg(item.stock)} disponibles</option>`).join('')}</select></label>` +
        date('Fecha de consumo', lot.purchased_on) + numeric('Cantidad utilizada (kg)', 'quantity', '0.001', '0.001') +
        `<label>Número de animal (opcional)<input name="animal_number" type="number" min="1" max="${lot.quantity}" step="1"></label>`;
      break;
    case 'duplicateFarmSale':
    case 'createReservation':
      if (!activeSpecies.length) {
        state.view = 'settings';
        $('#app-status').textContent = 'Habilitá una especie del catálogo para registrar la venta.';
        render();
        return;
      }
      title = action === 'duplicateFarmSale' ? 'Duplicar como nueva reserva' : 'Nueva reserva de animal faenado';
      fields = input('Cliente', 'customer', 'text', 'maxlength="120"', sale?.customer) +
        `<label>Vendedor<select name="seller_id" required>${sellerOptions(
          sale?.seller_id ?? state.settings.sellers.find((user) => user.username === state.session.user.name)?.id)}</select></label>` +
        saleSpecies(sale ? activeSpecies.find((item) => item.name === sale.species)?.name : lot?.species) +
        dateInput('Fecha de entrega acordada','date',sale?.delivered_on ?? today,'9999-12-31') +
        salePrice(sale?.price_per_kg) + saleEstimate(sale?.estimated_weight_kg) + saleLot +
        (sale ? '<p class="wide">La copia se guarda como pendiente y recibe su propio pesaje y cobro.</p>' : '');
      break;
    case 'editFarmSale':
      title = sale.customer ? 'Editar reserva' : 'Editar venta';
      fields = hidden('sale_id',id) +
        (sale.customer ? input('Cliente','customer','text','maxlength="120"',sale.customer) : '') +
        saleSpecies(sale.species) +
        dateInput(sale.customer ? 'Entrega acordada' : 'Fecha de entrega','date',sale.delivered_on,
          sale.customer || sale.status === 'pending' ? '9999-12-31' : today) +
        (sale.delivered_at ? dateInput('Fecha real de entrega','actual_delivery',sale.delivered_at,today) : '') +
        (sale.customer && sale.status === 'pending' ? '' : numeric('Peso faenado (kg)','weight_kg','0.001','0.001',sale.weight_kg)) +
        salePrice(sale.price_per_kg, Boolean(sale.customer)) +
        (sale.customer && sale.status === 'pending' ? saleEstimate(sale.estimated_weight_kg) : '') + saleLot +
        (sale.account ? '<p class="wide">Si cambia el total cobrado, Campo registra la diferencia como ajuste en Caja.</p>' : '');
      break;
    case 'deleteFarmSale':
      title = sale.customer ? 'Eliminar reserva' : 'Eliminar venta';
      fields = hidden('sale_id',id) +
        `<p class="wide">¿Eliminar el registro de <strong>${escape(sale.customer || sale.species)}</strong>?
          ${sale.lot_id && !sale.cancelled ? 'Se devuelve un animal al stock del lote.' : ''}
          ${sale.account ? 'El cobro se revierte en Caja.' : ''}</p>`;
      break;
    case 'deliverSale':
      title = 'Registrar entrega y forma de cobro';
      fields = hidden('sale_id',id) + date('Fecha real de entrega') +
        numeric('Peso faenado (kg)', 'weight_kg', '0.001', '0.001', Number(sale.weight_kg) ? sale.weight_kg : '') +
        `<label class="wide">¿Cómo te abonaron?<select name="account" required>
          <option value="">Seleccionar</option><option value="cash">Efectivo</option><option value="mp">Mercado Pago</option>
          <option value="pending">Pendiente de cobro</option></select></label>`;
      break;
    case 'collectSale':
      title = 'Cobrar ' + money.format(sale.total);
      fields = hidden('sale_id',id) + date('Fecha de cobro', sale.delivered_at ?? sale.delivered_on) + accountField('Cobrado en');
      break;
    case 'rescheduleReservation':
      title = 'Reprogramar entrega';
      fields = hidden('sale_id',id) + dateInput('Nueva fecha de entrega','date',sale.delivered_on,'9999-12-31');
      break;
    case 'cancelReservation':
      title = 'Cancelar reserva';
      fields = hidden('sale_id',id) + `<p class="wide">¿Confirmás que querés cancelar la reserva de ${escape(sale.customer)}?</p>`;
      break;
    case 'saveOpening':
      title = 'Saldos iniciales de caja';
      fields = '<p class="wide">Ingresá el saldo que tenía cada cuenta antes de los movimientos registrados en Caja.</p>' +
        price('Efectivo ($)', 'cash', state.cash?.opening.cash ?? 0) + price('Mercado Pago ($)', 'mp', state.cash?.opening.mp ?? 0);
      break;
    case 'createExpense':
      title = 'Registrar gasto general';
      fields = date('Fecha del gasto') + numeric('Monto ($)', 'amount', '0.01', '0.01') +
        input('Motivo del gasto', 'description', 'text', 'maxlength="255"') +
        `<label>¿Quién hizo el gasto?<select name="spender_id" required><option value="">Seleccionar</option>
          ${state.settings.sellers.map((user) => `<option value="${user.id}">${escape(user.username)}</option>`).join('')}</select></label>` +
        accountField('Medio de pago',false,true) + partnerFundingFields();
      break;
    case 'cashAdjustment':
      title = 'Ajustar saldo de Caja';
      fields = accountField() +
        '<label>Tipo de ajuste<select name="direction" required><option value="">Seleccionar</option>' +
        '<option value="add">Sumar dinero</option><option value="sub">Restar dinero</option></select></label>' +
        date('Fecha del ajuste') + numeric('Monto ($)','amount','0.01','0.01') +
        '<label class="wide">Motivo del ajuste<input name="description" maxlength="255" required></label>';
      break;
    case 'cashTransfer':
      title = 'Transferir entre cuentas';
      fields = date('Fecha de la transferencia') + numeric('Monto ($)', 'amount', '0.01', '0.01') +
        accountField('Cuenta de origen') + '<p class="wide">La transferencia ingresa en la otra cuenta.</p>';
      break;
    case 'createUser':
    case 'updateUser':
    case 'resetUserPassword':
    case 'deleteUser': {
      const user = state.activity.users.find((item) => Number(item.id) === id);
      const ownAccount = user?.id === state.session.user.id;
      const credentials = input('Contraseña nueva','password','password','minlength="12" maxlength="72" autocomplete="new-password"') +
        input('Confirmar contraseña','password_confirmation','password','minlength="12" maxlength="72" autocomplete="new-password"');
      if (action === 'deleteUser') {
        title = 'Eliminar usuario';
        fields = hidden('user_id',id) + `<p class="wide">¿Eliminar el acceso de <strong>${escape(user.username)}</strong>?
          Sus movimientos y ventas seguirán disponibles en el historial.</p>`;
      } else if (action === 'resetUserPassword') {
        title = 'Cambiar contraseña de ' + user.username;
        fields = hidden('user_id',id) + credentials;
      } else {
        title = user ? 'Editar usuario' : 'Nuevo usuario';
        fields = (user ? hidden('user_id',id) : '') + input('Usuario','username','text','maxlength="60" autocomplete="off"',user?.username) +
          `<label>Rol<select name="role" required>
            <option value="operator" ${ownAccount ? 'disabled' : ''}>Operador</option>
            <option value="admin" ${selected(Number(user?.is_admin),1)}>Administrador</option>
          </select></label>` + (user ? '' : credentials);
      }
      break;
    }
    case 'changePassword':
      title = 'Cambiar contraseña';
      fields = input('Contraseña actual','current_password','password','maxlength="72" autocomplete="current-password"') +
        input('Contraseña nueva','password','password','minlength="12" maxlength="72" autocomplete="new-password"');
      break;
    case 'savePartner': {
      const partner = state.settings.partners.find((item) => Number(item.id) === id);
      title = partner ? 'Editar socio' : 'Nuevo socio';
      fields = input('Nombre del socio', 'name', 'text', 'maxlength="120" class="wide"', partner?.name) +
        (partner ? hidden('partner_id', id) + `<label class="check"><input type="checkbox" name="active" value="1"
          ${checked(Number(partner.active))}> Socio activo</label>` : '');
      break;
    }
    case 'saveSpecies': {
      const item = catalog.find((entry) => Number(entry.id) === id);
      title = item ? 'Editar especie' : 'Nueva especie';
      fields = input('Nombre de la especie', 'name', 'text', 'maxlength="80"', item?.name) +
        (item ? hidden('species_id', id) + `<label class="check"><input type="checkbox" name="active" value="1"
          ${checked(Number(item.active))}> Disponible para nuevos lotes</label>` : '');
      break;
    }
    case 'deleteSpecies': {
      const item = catalog.find((entry) => Number(entry.id) === id);
      if (!item) return;
      title = 'Eliminar especie';
      fields = hidden('species_id', id) + `<p class="wide">¿Querés quitar <strong>${escape(item.name)}</strong> del catálogo?
        Los lotes que ya la usan conservarán su especie.</p>`;
      break;
    }
    case 'createContribution':
      title = 'Registrar aporte';
      fields = `<label>Socio<select name="partner_id" required><option value="">Seleccionar</option>
        ${state.settings.partners.filter((item) => Number(item.active)).map((item) =>
          `<option value="${item.id}">${escape(item.name)}</option>`).join('')}</select></label>` +
        numeric('Monto del aporte ($)', 'amount', '0.01', '0.01') + date('Fecha del aporte') + accountField('Recibido en (opcional)', true) +
        '<label class="wide">Motivo del aporte<textarea name="reason" maxlength="500" rows="3" required></textarea></label>';
      break;
    default:
      return;
  }
  state.editor = action === 'duplicateFarmSale' ? 'createReservation' : action;
  $('#editor-title').textContent = title;
  $('#editor-fields').innerHTML = fields;
  updateReservationEstimate($('#editor-form'));
  if (['createReservation','duplicateFarmSale','editFarmSale'].includes(action)) {
    const species = $('#editor-form').elements.species;
    fillReservationLots(species);
    const lotSelect = $('#editor-form').elements.lot_id;
    const lotId = String((sale ? sale.lot_id : lot?.id) ?? '');
    if (Array.from(lotSelect.options).some((option) => option.value === lotId)) lotSelect.value = lotId;
  }
  $('#editor-status').textContent = '';
  $('#submit-editor').textContent = ['deleteFarmSale','deleteUser'].includes(action) ? 'Eliminar' : action === 'deleteSpecies' ? 'Eliminar especie' : 'Guardar';
  $('#editor').showModal();
}

$('#editor-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = new FormData(event.currentTarget);
  for (const field of event.currentTarget.querySelectorAll('[data-date-min]')) {
    const date = isoDateInput(field.value);
    if (!date || date < field.dataset.dateMin || date > field.dataset.dateMax) {
      field.setCustomValidity(!date ? 'Ingresá una fecha válida en formato DD/MM/AAAA.' :
        `La fecha debe estar entre ${dateText(field.dataset.dateMin)} y ${dateText(field.dataset.dateMax)}.`);
      field.reportValidity();
      return;
    }
    field.value = dateText(date);
    form.set(field.name,date);
  }
  const buttons = event.currentTarget.querySelectorAll('button');
  buttons.forEach((item) => { item.disabled = true; });
  try {
    const result = await api(state.editor, form);
    if (result.user) {
      state.session.user = result.user;
      sessionView();
    }
    if (state.editor === 'createContribution') state.month = form.get('date').slice(0, 7);
    $('#editor').close();
    if (state.editor === 'saveRaffleTicket') {
      await loadRaffle(state.raffle.raffle.id, form.get('account') === 'pending'
        ? 'Número reservado como pendiente de pago.' : `Cobro registrado en ${accountNames[form.get('account')]}.`);
      await loadCommerceView('raffles');
      render();
      return;
    }
    const messages = {
      cashAdjustment: `Ajuste registrado en ${accountNames[form.get('account')]}.`,
      deleteFarmSale: 'Registro eliminado.',
      deleteSpecies: 'Especie eliminada del catálogo.',
      createUser: 'Usuario creado.',
      updateUser: 'Usuario actualizado.',
      deleteUser: 'Acceso eliminado.',
      resetUserPassword: 'Contraseña actualizada.',
      changePassword: 'Contraseña actualizada.',
      deliverSale: form.get('account') === 'pending' ? 'Entrega registrada. El cobro quedó pendiente.'
        : `Entrega registrada y cobro acreditado en ${accountNames[form.get('account')]}.`,
    };
    showToast(result.warning ?? messages[state.editor] ?? 'Registro guardado.',
      result.warning ? 'warning' : 'success');
    await refresh();
  } catch (error) {
    $('#editor-status').textContent = error.message;
    if (state.editor === 'saveRaffleTicket' && state.raffle) await loadRaffle(state.raffle.raffle.id);
  } finally {
    buttons.forEach((item) => { item.disabled = false; });
  }
});
$('#editor').addEventListener('cancel', (event) => {
  if ($('#close-editor').disabled) event.preventDefault();
});
function fillReservationLots(species) {
  const select = species.form.elements.lot_id;
  const saleId = species.form.elements.sale_id?.value;
  const currentLot = state.editor === 'editFarmSale' ? state.animalSales.find((sale) => String(sale.id) === saleId)?.lot_id : null;
  const lots = state.data.lots.filter((lot) => lot.species === species.value && (Number(lot.remaining) > 0 || lot.id === currentLot));
  select.replaceChildren(new Option('Sin asociar a un lote', ''),
    ...lots.map((lot) => new Option(`${lot.name} · ${units.format(lot.remaining)} disponibles`, lot.id)));
}
$('#editor-form').addEventListener('change', (event) => {
  const funding = $('#purchase-funding');
  if (funding && event.target.name === 'account') {
    const direct = event.target.value === 'partner';
    funding.hidden = !direct;
    funding.disabled = !direct;
    updateFundingTotal(event.currentTarget);
  }
  if (event.target.name === 'purchase_mode') {
    $('#lot-purchase-price-label').textContent = event.target.value === 'lot' ? 'Precio total del lote ($)' : 'Precio por unidad ($)';
    updateFundingTotal(event.currentTarget);
  }
  if (['createReservation','editFarmSale'].includes(state.editor) && event.target.name === 'species') fillReservationLots(event.target);
  if (event.target.name === 'purchase_unit') {
    const quantity = event.currentTarget.elements.quantity;
    const bag = event.target.value === 'bag';
    quantity.step = bag ? '1' : '0.001';
    quantity.min = state.editor === 'createForage' ? '0' : (bag ? '1' : '0.001');
    quantity.max = bag ? '99999999' : '99999999.999';
  }
});
$('#editor-form').addEventListener('input', (event) => {
  if (event.target.matches('[data-date-min]')) event.target.setCustomValidity('');
  updateFundingTotal(event.currentTarget);
  updateReservationEstimate(event.currentTarget);
});
$('#close-editor').onclick = $('#cancel-editor').onclick = () => $('#editor').close();
$('#raffle-content').addEventListener('click', (event) => {
  const number = event.target.closest('[data-ticket-id]');
  if (number) openEditor('saveRaffleTicket', Number(number.dataset.ticketId));
});

document.querySelector('nav').addEventListener('click', async (event) => {
  const view = event.target.closest('[data-view]')?.dataset.view;
  if (!view || !state.data) return;
  state.view = view;
  $('#app-status').textContent = '';
  if (view === 'contributions') loadReport(state.month);
  else {
    if (['animalSales','cash','raffles'].includes(view)) await loadCommerceView(view);
    if (view === 'activity' || view === 'users') await loadActivity();
    if (state.view === view && state.data) render();
  }
});
$('#content').addEventListener('click', async (event) => {
  const target = event.target.closest('[data-action]');
  if (!target) return;
  const { action, id } = target.dataset;
  if (action === 'refresh') return refresh();
  if (action === 'openRaffle') return loadRaffle(Number(id));
  if (action === 'feedPurchases') return openFeedPurchases(id);
  if (action === 'activityOlder' || action === 'activityLatest') {
    state.activityBefore = action === 'activityOlder' ? state.activity.next : '';
    await loadActivity();
    if (state.view === 'activity') render();
    return;
  }
  if (action === 'reserveFromLot') return openEditor('createReservation', Number(id));
  if (action === 'goForage') {
    state.view = 'forage';
    render();
    return;
  }
  if (action === 'goSettings') {
    state.view = 'settings';
    render();
    return;
  }
  if (action === 'findTelegramChats') {
    const form = target.closest('form');
    const status = form.querySelector('#telegram-chats-status');
    const field = form.querySelector('#telegram-chats-field');
    const select = form.querySelector('#telegram-chats');
    target.disabled = true;
    field.hidden = true;
    status.textContent = 'Buscando chats…';
    api(action, new FormData(form)).then(({chats}) => {
      if (!chats.length) {
        status.textContent = 'No se encontraron chats. Enviá un comando al bot y volvé a buscar.';
        return;
      }
      status.textContent = '';
      select.replaceChildren(new Option('Seleccionar', ''), ...chats.map(({id, name}) => new Option(`${name} · ${id}`, id)));
      field.hidden = false;
    }).catch((error) => {
      status.textContent = error.message;
    }).finally(() => { target.disabled = false; });
    return;
  }
  if (action === 'testSMTP' || action === 'testTelegram') {
    target.disabled = true;
    api(action, new FormData()).then(() => {
      showToast(action === 'testTelegram'
        ? 'Mensaje de prueba enviado al chat guardado.'
        : 'Correo de prueba enviado con la configuración guardada.');
    }).catch((error) => {
      showToast(error.message, 'error');
    }).finally(() => { target.disabled = false; });
    return;
  }
  openEditor(action, Number(id));
});
$('#content').addEventListener('change', async (event) => {
  const select = event.target;
  if (select.form?.id === 'logo-form' && select.name === 'photo') {
    const file = select.files[0];
    const preview = $('#logo-preview');
    if (file?.size > 5 * 1024 * 1024) {
      select.value = '';
      showToast('El logo debe pesar hasta 5 MB.', 'error');
    }
    const chosen = select.files[0];
    const url = chosen ? URL.createObjectURL(chosen) : '';
    preview.hidden = !chosen && !state.settings.hasLogo;
    preview.nextElementSibling.hidden = !preview.hidden;
    if (chosen) {
      preview.onload = preview.onerror = () => URL.revokeObjectURL(url);
      preview.src = url;
    } else if (state.settings.hasLogo) preview.src = logoURL;
    return;
  }
  if (select.matches('select[data-seller-sale]')) {
    const sale = state.animalSales?.find((item) => String(item.id) === select.dataset.sellerSale);
    if (!sale) return;
    const seller = state.settings.sellers.find((user) => String(user.id) === select.value);
    if (!seller) return;
    const fields = new FormData();
    fields.set('sale_id', sale.id);
    fields.set('seller_id', seller.id);
    select.disabled = true;
    try {
      await api('assignSaleSeller', fields);
      sale.seller_id = seller.id;
      showToast(`Vendedor guardado: ${seller.username}.`);
    } catch (error) {
      select.value = sale.seller_id ?? '';
      showToast(error.message, 'error');
    } finally {
      select.disabled = false;
    }
    return;
  }
  if (event.target.id === 'activity-user') {
    state.activityActor = event.target.value;
    state.activityBefore = '';
    await loadActivity();
    if (state.view === 'activity') {
      render();
      $('#activity-user').focus();
    }
    return;
  }
  if (event.target.id === 'sale-filter') {
    state.saleFilter = event.target.value;
    render();
    $('#sale-filter').focus();
  }
  if (event.target.id === 'telegram-chats' && event.target.value) {
    event.target.form.elements.chat_id.value = event.target.value;
  }
});
$('#content').addEventListener('input', (event) => {
  if (event.target.id === 'report-month') event.target.setCustomValidity('');
});
$('#content').addEventListener('submit', async (event) => {
  const form = event.target;
  if (form.id === 'report-month-form') {
    event.preventDefault();
    const field = $('#report-month');
    const value = field.value.trim();
    const month = /^(0[1-9]|1[0-2])\/([1-9]\d{3})$/.exec(value) ??
      /^(0[1-9]|1[0-2])([1-9]\d{3})$/.exec(value);
    const iso = month ? `${month[2]}-${month[1]}` : '';
    if (!iso || iso > state.data.today.slice(0,7)) {
      field.setCustomValidity('Ingresá un mes válido en formato MM/AAAA hasta el mes actual.');
      field.reportValidity();
      return;
    }
    $('#app-status').textContent = '';
    await loadReport(iso);
    return;
  }
  const actions = {'theme-form': 'saveTheme', 'smtp-form': 'saveSMTP', 'telegram-form': 'saveTelegram',
    'logo-form': event.submitter?.value === 'reset' ? 'resetLogo' : 'saveLogo'};
  const action = actions[form.id];
  if (!action) return;
  event.preventDefault();
  const submit = event.submitter;
  const fields = action === 'resetLogo' ? new FormData() : new FormData(form);
  if (submit) submit.disabled = true;
  try {
    await api(action, fields);
    if (form.id === 'logo-form') refreshLogo();
    showToast('Configuración guardada.');
    await refresh();
  } catch (error) {
    showToast(error.message, 'error');
  } finally {
    if (submit) submit.disabled = false;
  }
});
$('#login-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const submit = form.querySelector('button');
  submit.disabled = true;
  $('#login-status').textContent = '';
  try {
    state.session ??= await api('session');
    state.session = await api('login', new FormData(form));
    form.reset();
    sessionView();
    await refresh();
  } catch (error) {
    $('#login-status').textContent = error.message;
  } finally {
    submit.disabled = false;
  }
});
$('#logout').onclick = async () => {
  try {
    state.session = await api('logout', new FormData());
    sessionView();
  } catch (error) {
    $('#app-status').textContent = error.message;
  }
};
$('#change-password').onclick = () => openEditor('changePassword');
window.addEventListener('resize', drawCharts);

(async function start() {
  try {
    state.session = await api('session');
    sessionView();
    if (state.session.user) await refresh();
  } catch (error) {
    sessionView();
    $('#login-status').textContent = error.message;
  }
})();
