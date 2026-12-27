// api.js — shared fetch helpers, loaded as a plain <script> on every page.
// Build the API path from the current page so the app works both at the
// domain root and inside a local Apache subfolder.

const ParkEaseAPI = (() => {
  function getApiBase() {
    try {
      const base = document.baseURI || window.location.href;
      const url = new URL(base);
      let path = url.pathname;
      if (!path.endsWith('/')) {
        if (/\.[a-zA-Z0-9]+$/.test(path)) {
          path = path.substring(0, path.lastIndexOf('/') + 1);
        } else {
          path = path + '/';
        }
      }
      return new URL('api/', `${url.origin}${path}`).pathname;
    } catch (_) {
      return 'api/';
    }
  }

  const API_BASE = getApiBase();

  function apiPath(path) {
    const cleanPath = path.replace(/^\/+/, '').replace(/^api\//, '');
    return `${API_BASE}${cleanPath}`;
  }

  async function request(path, options = {}) {
    const res = await fetch(apiPath(path), {
      headers: { 'Content-Type': 'application/json' },
      ...options,
    });
    if (!res.ok) {
      const body = await res.json().catch(() => ({}));
      const err = new Error(body.message || `Request failed (${res.status})`);
      err.status = res.status;
      throw err;
    }
    // Guard against non-JSON responses (e.g. raw PHP served by a static server)
    const text = await res.text();
    try {
      return JSON.parse(text);
    } catch (_) {
      throw new Error('API unavailable (server returned non-JSON response)');
    }
  }

  const DURATIONS = [
    { hours: 1, label: '1 hour', rate: 40 },
    { hours: 2, label: '2 hours', rate: 70 },
    { hours: 4, label: '4 hours', rate: 120 },
    { hours: 24, label: 'Full day', rate: 250 },
  ];

  const MOCK_ZONES = [
    { id: 1, name: 'New Road', location: 'Kathmandu', freeSlots: 12, totalSlots: 40 },
    { id: 2, name: 'Khusibu', location: 'Kathmandu', freeSlots: 3, totalSlots: 20 },
    { id: 3, name: 'Baneshwor', location: 'Kathmandu', freeSlots: 27, totalSlots: 50 },
    { id: 4, name: 'Patan Durbar', location: 'Lalitpur', freeSlots: 1, totalSlots: 15 },
  ];

  return {
    getDurationOptions() {
      // Kept as a fallback shape only — real prices now come from
      // getRates(), which hits the database.
      return DURATIONS;
    },

    async getRates() {
      try {
        return await request('/api/rates.php');
      } catch (err) {
        console.warn('[api] rates fallback:', err.message);
        return DURATIONS;
      }
    },

    async updateRates(token, rates) {
      try {
        return await request('/api/admin/update-rates.php', {
          method: 'POST',
          body: JSON.stringify({ token, rates }),
        });
      } catch (err) {
        console.warn('[api] update-rates fallback:', err.message);
        return { success: true, message: 'Demo mode: rate change not actually saved.' };
      }
    },

    async updateLocations(token, locations) {
      try {
        return await request('/api/admin/update-locations.php', {
          method: 'POST',
          body: JSON.stringify({ token, locations }),
        });
      } catch (err) {
        if (err.status) {
          return { success: false, message: err.message || 'Could not update locations.' };
        }
        console.warn('[api] update-locations fallback:', err.message);
        let baseZones = MOCK_ZONES;
        try {
          const saved = JSON.parse(localStorage.getItem('parkease_demo_zones') || 'null');
          if (Array.isArray(saved) && saved.length > 0) baseZones = saved;
        } catch (_) {}
        const updatedZones = baseZones.map((z) => {
          const match = locations.find((l) => Number(l.id) === Number(z.id));
          return match
            ? { ...z, name: match.name, location: match.location }
            : z;
        });
        try {
          localStorage.setItem('parkease_demo_zones', JSON.stringify(updatedZones));
        } catch (_) {}
        return {
          success: true,
          demo: true,
          locations: updatedZones,
          message: 'Demo mode: locations saved locally (API unavailable).',
        };
      }
    },

    async cancelBooking(token, bookingToken) {
      try {
        return await request('/api/admin/cancel-booking.php', {
          method: 'POST',
          body: JSON.stringify({ token, booking_token: bookingToken }),
        });
      } catch (err) {
        console.warn('[api] cancel-booking fallback:', err.message);
        return { success: true, message: 'Demo mode: cancellation not actually saved.' };
      }
    },

    async sendGmailOTP(email, purpose = 'register') {
      try {
        return await request('/api/auth/send-otp.php', {
          method: 'POST',
          body: JSON.stringify({ email, purpose }),
        });
      } catch (err) {
        return {
          success: false,
          message: err.message || 'Could not send OTP code. Please try again.',
        };
      }
    },

    async verifyGmailOTP(email, code, purpose = 'register') {
      try {
        return await request('/api/auth/verify-otp.php', {
          method: 'POST',
          body: JSON.stringify({ email, code, purpose }),
        });
      } catch (err) {
        return {
          success: false,
          message: err.message || 'Invalid or expired OTP code.',
        };
      }
    },

    async userLogin(email, password) {
      try {
        return await request('/api/auth/user-auth.php', {
          method: 'POST',
          body: JSON.stringify({ mode: 'login', email, password }),
        });
      } catch (err) {
        // Offline / static-server fallback: check localStorage users
        const users = JSON.parse(localStorage.getItem('parkease_users') || '[]');
        const user = users.find(u => u.email === email && u.password === password);
        if (user) {
          const token = 'demo-' + Date.now();
          return { success: true, token, user: { name: user.name, email: user.email, phone: user.phone } };
        }
        return { success: false, message: 'Invalid email or password.' };
      }
    },

    async userRegister(name, email, phone, password, otpCode = '') {
      try {
        return await request('/api/auth/user-auth.php', {
          method: 'POST',
          body: JSON.stringify({ mode: 'register', name, email, phone, password, otp_code: otpCode }),
        });
      } catch (err) {
        return {
          success: false,
          message: err.message || 'Could not complete registration. Please check your OTP code and try again.',
        };
      }
    },

    async getMe(token) {
      if (!token) return { success: false, message: 'No token' };
      try {
        return await request(`/api/auth/me.php?token=${encodeURIComponent(token)}`);
      } catch (err) {
        // Demo mode: retrieve active cached session
        const email = localStorage.getItem('parkease_email') || 'driver.demo@gmail.com';
        const name = localStorage.getItem('parkease_name') || 'Demo Driver';
        return { success: true, user: { email, name, phone: '9800000000' }, demo: true };
      }
    },

    async adminLogin(email, password) {
      try {
        return await request('/api/auth/admin-login.php', {
          method: 'POST',
          body: JSON.stringify({ email, password }),
        });
      } catch (err) {
        return { success: false, message: err.message || 'Could not sign in.' };
      }
    },

    async requestPasswordReset(email, code, newPassword) {
      try {
        return await request('/api/auth/forgot-password.php', {
          method: 'POST',
          body: JSON.stringify({ email, code, new_password: newPassword }),
        });
      } catch (err) {
        // Demo mode: simulate password reset success
        console.warn('[api] requestPasswordReset demo fallback for:', email);
        const users = JSON.parse(localStorage.getItem('parkease_users') || '[]');
        const user = users.find(u => u.email === email);
        if (user) {
          user.password = newPassword;
          localStorage.setItem('parkease_users', JSON.stringify(users));
        }
        return { success: true, message: '[DEMO] Password has been reset successfully. You can now log in.' };
      }
    },

    async getZones() {
      try {
        return await request('/api/zones.php');
      } catch (err) {
        console.warn('[api] zones fallback:', err.message);
        try {
          const saved = JSON.parse(localStorage.getItem('parkease_demo_zones') || 'null');
          if (Array.isArray(saved) && saved.length > 0) return saved;
        } catch (_) {}
        return MOCK_ZONES;
      }
    },

    async getSlots(zoneId) {
      try {
        return await request(`/api/slots.php?zone_id=${encodeURIComponent(zoneId)}`);
      } catch (err) {
        console.warn('[api] slots fallback:', err.message);
        return null;
      }
    },

    async createBooking({ zoneId, slotId, slotNumber, hours, token, sendToEmail, paymentMethod = 'counter', vehicleType, vehicleNumber }) {
      try {
        return await request('/api/bookings.php', {
          method: 'POST',
          body: JSON.stringify({
            zone_id: zoneId,
            slot_id: slotId || slotNumber,
            slot_number: slotNumber || slotId,
            hours,
            token,
            send_to_email: sendToEmail,
            payment_method: paymentMethod,
            vehicle_type: vehicleType,
            vehicle_number: vehicleNumber,
          }),
        });
      } catch (err) {
        if (err.status) {
          return {
            success: false,
            message: err.message || 'Booking failed. Please try again.',
          };
        }
        // Offline / static-server demo mode only
        console.warn('[api] createBooking demo fallback');
        const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        let code = 'PE-';
        for (let i = 0; i < 6; i++) code += chars.charAt(Math.floor(Math.random() * chars.length));
        return {
          success: true,
          booking_token: code,
          vehicle_type: vehicleType,
          vehicle_number: vehicleNumber,
          message: `[DEMO] Booking confirmed! Token ${code} sent to ${sendToEmail || 'your email'}.`,
          demo: true
        };
      }
    },

    async getAdminStats(token) {
      try {
        return await request(`/api/admin/stats.php?token=${encodeURIComponent(token)}`);
      } catch (err) {
        console.warn('[api] admin stats fallback:', err.message);
        return { freeSlots: 43, revenueToday: 4320, bookingsToday: 38 };
      }
    },

    async getAdminBookings(token) {
      try {
        return await request(`/api/admin/bookings.php?token=${encodeURIComponent(token)}`);
      } catch (err) {
        console.warn('[api] admin bookings fallback:', err.message);
        return [
          { id: 'PE-482913', zone: 'New Road', duration: '2 hours', amount: 70, status: 'Active' },
          { id: 'PE-482910', zone: 'Khusibu', duration: '1 hour', amount: 40, status: 'Completed' },
          { id: 'PE-482905', zone: 'Baneshwor', duration: 'Full day', amount: 250, status: 'Completed' },
        ];
      }
    },

    // Returns live slot status for a zone from the database.
    // Falls back to null so the caller can use its own mock data.
    async getSlotStatus(zoneId) {
      try {
        return await request(`/api/slot-status.php?zone_id=${encodeURIComponent(zoneId)}`);
      } catch (err) {
        console.warn('[api] slot-status fallback:', err.message);
        return null; // slot-status.html will use its built-in mock on null
      }
    },

    // ── Khalti e-Payment v2 ─────────────────────────────────────────────

    async initiateKhaltiPayment({ zoneId, slotId, slotNumber, hours, token, sendToEmail, vehicleType, vehicleNumber }) {
      try {
        return await request('/api/khalti/initiate.php', {
          method: 'POST',
          body: JSON.stringify({
            zone_id: zoneId,
            slot_id: slotId || slotNumber,
            slot_number: slotNumber || slotId,
            hours,
            token,
            send_to_email: sendToEmail,
            vehicle_type: vehicleType,
            vehicle_number: vehicleNumber,
          }),
        });
      } catch (err) {
        console.error('[api] Khalti initiate failed:', err.message);
        return { success: false, message: err.message || 'Could not connect to Khalti.' };
      }
    },

    async verifyKhaltiPayment(pidx, bookingToken) {
      try {
        return await request('/api/khalti/verify.php', {
          method: 'POST',
          body: JSON.stringify({ pidx, booking_token: bookingToken }),
        });
      } catch (err) {
        console.error('[api] Khalti verify failed:', err.message);
        return { success: false, message: err.message || 'Payment verification failed.' };
      }
    },
  };
})();
