const token = localStorage.getItem('parkease_admin_token');
if (!token) {
  window.location.href = 'admin-login.html';
}

document.getElementById('logoutBtn').addEventListener('click', () => {
  localStorage.removeItem('parkease_admin_token');
  window.location.href = 'admin-login.html';
});

let currentRates = [];
let currentZones = [];
let isEditingLocations = false;

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

const locationsCard = document.getElementById('locationsCard');
const locationsBanner = document.getElementById('locationsBanner');
const changeLocationsBtn = document.getElementById('changeLocationsBtn');
const saveLocationsBtn = document.getElementById('saveLocationsBtn');
const cancelLocationsBtn = document.getElementById('cancelLocationsBtn');

function updateLocationButtons() {
  changeLocationsBtn.hidden = isEditingLocations;
  saveLocationsBtn.hidden = !isEditingLocations;
  cancelLocationsBtn.hidden = !isEditingLocations;
}

function vehicleTypeBadge(type) {
  if (type === 'two_wheeler') return '🛵 2W Only';
  if (type === 'four_wheeler') return '🚗 4W Only';
  return '🛵🚗 2W & 4W';
}

function formatShortTime(dtStr) {
  if (!dtStr) return '—';
  const d = new Date(dtStr.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return dtStr;
  return d.toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

function renderLocations() {
  updateLocationButtons();

  if (!currentZones || currentZones.length === 0) {
    locationsCard.innerHTML = `<p style="font-size:13.5px; color:var(--slate-500);">No locations found.</p>`;
    return;
  }

  if (!isEditingLocations) {
    locationsCard.innerHTML = currentZones.map((z) => {
      const vType = z.vehicleType || 'both';
      return `
      <div class="location-row" data-zone-id="${Number(z.id)}">
        <div class="location-summary">
          <div class="location-info">
            <span class="location-name">${escapeHtml(z.name)}</span>
            <span class="location-addr">${escapeHtml(z.location || 'No address set')}</span>
          </div>
          <div class="location-meta">
            <span class="vehicle-type-badge">${vehicleTypeBadge(vType)}</span>
            <span>Zone #${Number(z.id)}</span>
            <span class="location-slots-pill">${Number(z.freeSlots ?? 0)} / ${Number(z.totalSlots ?? 0)} free</span>
          </div>
        </div>
      </div>
    `;
    }).join('');
    return;
  }

  locationsCard.innerHTML = currentZones.map((z) => {
    const vType = z.vehicleType || 'both';
    return `
    <div class="location-row" data-zone-id="${Number(z.id)}">
      <div class="location-edit-header">
        <span>Zone #${Number(z.id)}</span>
        <span>${Number(z.freeSlots ?? 0)} / ${Number(z.totalSlots ?? 0)} free</span>
      </div>
      <div class="location-edit-fields">
        <div class="location-field">
          <label for="zone-name-${Number(z.id)}">Zone name</label>
          <input id="zone-name-${Number(z.id)}" type="text" maxlength="100" data-field="name" value="${escapeHtml(z.name)}" placeholder="e.g. New Road">
        </div>
        <div class="location-field">
          <label for="zone-loc-${Number(z.id)}">Location / address</label>
          <input id="zone-loc-${Number(z.id)}" type="text" maxlength="150" data-field="location" value="${escapeHtml(z.location || '')}" placeholder="e.g. Kathmandu">
        </div>
        <div class="location-field">
          <label for="zone-type-${Number(z.id)}">Parking vehicle type</label>
          <select id="zone-type-${Number(z.id)}" data-field="vehicle_type">
            <option value="both" ${vType === 'both' ? 'selected' : ''}>Both (2W &amp; 4W)</option>
            <option value="two_wheeler" ${vType === 'two_wheeler' ? 'selected' : ''}>Two-Wheeler Only</option>
            <option value="four_wheeler" ${vType === 'four_wheeler' ? 'selected' : ''}>Four-Wheeler Only</option>
          </select>
        </div>
      </div>
    </div>
  `;
  }).join('');

  const firstInput = locationsCard.querySelector('input[data-field="name"]');
  if (firstInput) firstInput.focus();
}

async function loadLocations() {
  locationsCard.innerHTML = `<p style="font-size:13.5px; color:var(--slate-500);">Loading locations…</p>`;
  try {
    currentZones = await ParkEaseAPI.getZones();
  } catch (err) {
    currentZones = [];
    locationsBanner.className = 'status-banner show error';
    locationsBanner.textContent = err.message || 'Could not load locations.';
  }
  renderLocations();
}

changeLocationsBtn.addEventListener('click', () => {
  locationsBanner.className = 'status-banner';
  locationsBanner.textContent = '';
  isEditingLocations = true;
  renderLocations();
});

cancelLocationsBtn.addEventListener('click', () => {
  locationsBanner.className = 'status-banner';
  locationsBanner.textContent = '';
  isEditingLocations = false;
  renderLocations();
});

saveLocationsBtn.addEventListener('click', async () => {
  const rows = Array.from(locationsCard.querySelectorAll('.location-row'));
  if (rows.length === 0) return;

  const updated = [];
  for (const row of rows) {
    const id = Number(row.dataset.zoneId);
    const nameInput = row.querySelector('input[data-field="name"]');
    const locInput = row.querySelector('input[data-field="location"]');
    const typeSelect = row.querySelector('select[data-field="vehicle_type"]');
    if (!nameInput || !locInput) continue;

    const name = nameInput.value.trim();
    const location = locInput.value.trim();
    const vehicle_type = typeSelect ? typeSelect.value : 'both';

    if (!name) {
      locationsBanner.className = 'status-banner show error';
      locationsBanner.textContent = `Zone #${id} name cannot be empty.`;
      nameInput.focus();
      return;
    }

    updated.push({ id, name, location, vehicle_type });
  }

  locationsBanner.className = 'status-banner';
  saveLocationsBtn.disabled = true;
  cancelLocationsBtn.disabled = true;
  saveLocationsBtn.textContent = 'Saving…';

  const res = await ParkEaseAPI.updateLocations(token, updated);

  saveLocationsBtn.disabled = false;
  cancelLocationsBtn.disabled = false;
  saveLocationsBtn.textContent = 'Save location changes';

  locationsBanner.className = `status-banner show ${res.success ? 'info' : 'error'}`;
  locationsBanner.textContent = res.message || (res.success ? 'Locations saved.' : 'Could not save locations.');

  if (res.success) {
    if (Array.isArray(res.locations) && res.locations.length > 0) {
      currentZones = res.locations;
    } else {
      currentZones = await ParkEaseAPI.getZones();
    }
    isEditingLocations = false;
    renderLocations();
    await loadBookings();
  }
});

async function loadStats() {
  const stats = await ParkEaseAPI.getAdminStats(token);
  document.getElementById('statFreeSlots').textContent = stats.freeSlots;
  document.getElementById('statRevenue').textContent = `NPR ${stats.revenueToday.toLocaleString()}`;
  document.getElementById('statBookings').textContent = stats.bookingsToday;
}

async function loadBookings() {
  const bookings = await ParkEaseAPI.getAdminBookings(token);
  const body = document.getElementById('bookingsBody');

  if (bookings.length === 0) {
    body.innerHTML = `<tr><td colspan="8" style="text-align:center; color:var(--ink-soft);">No bookings yet today.</td></tr>`;
    return;
  }

  body.innerHTML = bookings.map((b) => {
    const typeShort = b.vehicleType === 'two_wheeler' ? '🛵 2W' : '🚗 4W';
    const vehText = b.vehicleNumber && b.vehicleNumber !== '—'
      ? `${escapeHtml(b.vehicleNumber)} <span style="color:var(--slate-500); font-size:11.5px;">(${typeShort})</span>`
      : `<span style="color:var(--slate-400);">—</span>`;
    return `
    <tr>
      <td style="font-family:monospace;">${escapeHtml(b.id)}</td>
      <td>${escapeHtml(b.zone)}</td>
      <td>${vehText}</td>
      <td>${escapeHtml(b.duration)}</td>
      <td style="font-size:12.5px; color:var(--slate-600);">${escapeHtml(formatShortTime(b.endTime))}</td>
      <td>NPR ${escapeHtml(b.amount)}</td>
      <td><span class="status-pill ${escapeHtml(b.status.toLowerCase())}">${escapeHtml(b.status)}</span></td>
      <td>
        ${b.status === 'Active'
          ? `<button class="logout-btn cancel-btn" data-token="${escapeHtml(b.id)}" style="padding:5px 12px; font-size:12.5px;">Cancel</button>`
          : '—'}
      </td>
    </tr>
  `;
  }).join('');

  body.querySelectorAll('.cancel-btn').forEach((btn) => {
    btn.addEventListener('click', async () => {
      btn.disabled = true;
      btn.textContent = 'Cancelling…';
      const res = await ParkEaseAPI.cancelBooking(token, btn.dataset.token);
      if (res.success) {
        await Promise.all([loadStats(), loadBookings()]);
      } else {
        alert(res.message || 'Could not cancel booking.');
        btn.disabled = false;
        btn.textContent = 'Cancel';
      }
    });
  });
}

async function loadRates() {
  currentRates = await ParkEaseAPI.getRates();
  const card = document.getElementById('rateCard');
  card.innerHTML = currentRates.map((r) => `
    <div class="rate-row">
      <span>${escapeHtml(r.label)}</span>
      <div>NPR <input type="number" min="0" value="${Number(r.rate)}" data-hours="${Number(r.hours)}"></div>
    </div>
  `).join('');
}

document.getElementById('saveRatesBtn').addEventListener('click', async () => {
  const inputs = document.querySelectorAll('#rateCard input');
  const updated = Array.from(inputs).map((input) => ({
    hours: Number(input.dataset.hours),
    rate: Number(input.value),
  }));

  const banner = document.getElementById('rateBanner');
  const btn = document.getElementById('saveRatesBtn');
  btn.disabled = true;
  btn.textContent = 'Saving…';

  const res = await ParkEaseAPI.updateRates(token, updated);

  btn.disabled = false;
  btn.textContent = 'Save price changes';
  banner.className = `status-banner show ${res.success ? 'info' : 'error'}`;
  banner.textContent = res.message || (res.success ? 'Rates saved.' : 'Could not save rates.');
});

loadStats();
loadBookings();
loadLocations();
loadRates();
