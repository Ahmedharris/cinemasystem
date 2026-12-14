/* =====================================================================
   QISSA demo database  (front-end only)

   Mirrors the 20-table schema in /database/schema.sql, using the SAME table
   and column names, so every screen can later be wired to PHP/MySQL by
   replacing this module with API calls.

   Tables: cinema, user_account, audit_log, genre, movie, movie_genre,
   movie_review, screen, seat_category, seat, showtime, showtime_price,
   promotion, booking, booking_seat, ticket, payment, food_item, food_order,
   order_detail.

   The business rules from the ERD (seat holds, no double booking, one ticket
   per seat, refunds, overlap check, price snapshots) are enforced in the
   services below, the way the PHP + MySQL layer will do it.
   Data is persisted in localStorage.
   ===================================================================== */

import { clearToken } from './token';

/* NOTE: the "Users & Security" module (user_account, audit_log) now lives in the
   Laravel/MySQL backend. Signing in, registering and managing users go through
   src/lib/api.js; the rows returned by the API are mirrored into the tables below
   (see auth.startSession / syncUsers) so the screens that are not connected yet
   (bookings, reports, ...) can still show names. */

const VERSION = 7;
const KEY = `qissa_db_v${VERSION}`;
const SESSION_KEY = 'qissa_session';

export const CURRENCY = 'Rs.';
export const HOLD_MINUTES = 10;       // seats are held while the customer pays
export const MAX_SEATS = 8;           // per booking
export const CANCEL_CUTOFF_HOURS = 2; // free cancellation until 2h before the show

/* ------------------------------------------------------------ time utils */
const pad = (n) => String(n).padStart(2, '0');
export const fmtDT = (d) =>
  `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
export const fmtD = (d) => fmtDT(d).slice(0, 10);
export const parseDT = (s) => {
  if (!s) return null;
  const [d, t = '00:00:00'] = s.split(' ');
  const [y, m, dd] = d.split('-').map(Number);
  const [h, mi, se = 0] = t.split(':').map(Number);
  return new Date(y, m - 1, dd, h, mi, se);
};
export const addMinutes = (d, m) => new Date(d.getTime() + m * 60000);
export const now = () => new Date();

export function appError(message) {
  const e = new Error(message);
  e.userMessage = message;
  return e;
}

/* ------------------------------------------------------------ core state */
const PK = {
  cinema: 'cinema_id', user_account: 'user_id', audit_log: 'audit_id', genre: 'genre_id', movie: 'movie_id',
  movie_review: 'review_id', screen: 'screen_id', seat_category: 'seat_category_id', seat: 'seat_id',
  showtime: 'showtime_id', promotion: 'promotion_id', booking: 'booking_id', booking_seat: 'booking_seat_id',
  ticket: 'ticket_id', payment: 'payment_id', food_item: 'food_item_id', food_order: 'food_order_id',
  order_detail: 'order_detail_id'
};

let data = null;
let version = 0;
let seeding = false;
const listeners = new Set();

export const subscribe = (fn) => { listeners.add(fn); return () => listeners.delete(fn); };
export const getVersion = () => version;

function persist() {
  try { if (typeof localStorage !== 'undefined') localStorage.setItem(KEY, JSON.stringify(data)); } catch { /* quota */ }
}
export function save() {
  if (seeding) return;
  persist();
  version += 1;
  listeners.forEach((fn) => fn());
}

const get = (table, id) => { const k = PK[table]; return data[table].find((r) => r[k] === Number(id)); };
const nextId = (table) => { const k = PK[table]; let m = 0; for (const r of data[table]) if (r[k] > m) m = r[k]; return m + 1; };
function insertRaw(table, row) {
  const k = PK[table];
  if (k && row[k] == null) row[k] = nextId(table);
  data[table].push(row);
  return row;
}
export const table = (name) => data[name];

/* ------------------------------------------------------------ seed data */
const SLOTS = ['11:30', '14:45', '18:00', '21:15'];
const BASE_PRICE = { STANDARD: 800, '3D': 1000, IMAX: 1400, VIP: 1800 };

function seatCategoryForRow(screen, rowIdx, rows) {
  if (screen.screen_type === 'VIP') return rowIdx < 2 ? 2 : 3;
  const vipRows = 2, premiumRows = rows >= 8 ? 3 : 2;
  if (rowIdx >= rows - vipRows) return 3;
  if (rowIdx >= rows - vipRows - premiumRows) return 2;
  return 1;
}
export function generateSeats(screenId, rows, cols, screenType = 'STANDARD') {
  const out = [];
  for (let r = 0; r < rows; r++) {
    const label = String.fromCharCode(65 + r);
    for (let n = 1; n <= cols; n++) {
      out.push({ screen_id: screenId, seat_category_id: seatCategoryForRow({ screen_type: screenType }, r, rows), row_label: label, seat_number: n, seat_status: 'ACTIVE' });
    }
  }
  return out;
}

function genDay(date) {
  const ds = fmtD(date);
  if (data.showtime.some((s) => s.start_time.startsWith(ds))) return;
  const nowShowing = data.movie.filter((m) => m.movie_status === 'NOW_SHOWING');
  if (!nowShowing.length) return;
  const dayNo = Math.floor(date.getTime() / 86400000);
  const n = now();
  data.screen.forEach((sc, si) => {
    if (sc.screen_status !== 'ACTIVE') return;
    SLOTS.forEach((t, ti) => {
      const mv = nowShowing[(si * 2 + ti + dayNo) % nowShowing.length];
      const [h, m] = t.split(':').map(Number);
      const start = new Date(date.getFullYear(), date.getMonth(), date.getDate(), h, m);
      const end = addMinutes(start, mv.duration_minutes + 15);
      const base = BASE_PRICE[sc.screen_type];
      const row = insertRaw('showtime', {
        movie_id: mv.movie_id, screen_id: sc.screen_id, start_time: fmtDT(start), end_time: fmtDT(end),
        audio_language: mv.language, subtitle_language: mv.language === 'English' ? (ti % 2 === 0 ? 'Urdu' : null) : 'English',
        base_price: base, show_status: end < n ? 'COMPLETED' : 'ON_SALE', created_by: 6
      });
      data.seat_category.forEach((c) =>
        data.showtime_price.push({ showtime_id: row.showtime_id, seat_category_id: c.seat_category_id, price: Math.round((base * c.price_multiplier) / 10) * 10 }));
    });
  });
}

function buildSeed() {
  const n = now();
  const day = (offset, h = 12, m = 0) => fmtDT(new Date(n.getFullYear(), n.getMonth(), n.getDate() + offset, h, m));
  const d = (offset) => fmtD(new Date(n.getFullYear(), n.getMonth(), n.getDate() + offset));

  const db = {
    meta: { version: VERSION, seeded_at: fmtDT(n) },
    cinema: [], user_account: [], audit_log: [], genre: [], movie: [], movie_genre: [], movie_review: [],
    screen: [], seat_category: [], seat: [], showtime: [], showtime_price: [], promotion: [], booking: [],
    booking_seat: [], ticket: [], payment: [], food_item: [], food_order: [], order_detail: []
  };
  data = db;
  seeding = true;

  db.cinema = [
    { cinema_id: 1, cinema_name: 'QISSA Gulberg', city: 'Lahore', address: 'MM Alam Road, Gulberg III', contact_number: '042-111-246-362', cinema_status: 'ACTIVE' },
    { cinema_id: 2, cinema_name: 'QISSA DHA', city: 'Karachi', address: 'Zamzama Boulevard, Phase 5, DHA', contact_number: '021-111-246-362', cinema_status: 'ACTIVE' },
    { cinema_id: 3, cinema_name: 'QISSA F-7', city: 'Islamabad', address: 'Jinnah Super Market, F-7 Markaz', contact_number: '051-111-246-362', cinema_status: 'ACTIVE' }
  ];

  const pw = '$demo$demo1234';
  const user = (id, role, cinema, name, email, phone, status = 'ACTIVE', created = -90) => ({
    user_id: id, role, cinema_id: cinema, full_name: name, email, phone, password_hash: pw, account_status: status,
    created_at: day(created, 10), last_login_at: day(-1, 9)
  });
  db.user_account = [
    user(1, 'CUSTOMER', null, 'Ali Raza', 'ali.raza@example.com', '0300-1112233', 'ACTIVE', -80),
    user(2, 'CUSTOMER', null, 'Sara Khan', 'sara.khan@example.com', '0301-2223344', 'ACTIVE', -60),
    user(3, 'CUSTOMER', null, 'Hamza Ahmed', 'hamza.ahmed@example.com', '0321-3334455', 'ACTIVE', -45),
    user(4, 'CUSTOMER', null, 'Ayesha Malik', 'ayesha.malik@example.com', '0333-4445566', 'ACTIVE', -30),
    user(5, 'CUSTOMER', null, 'Usman Tariq', 'usman.tariq@example.com', '0345-5556677', 'ACTIVE', -12),
    user(6, 'ADMIN', null, 'System Admin', 'admin@qissa.pk', '042-111-246-362', 'ACTIVE', -200),
    user(7, 'MANAGER', 1, 'Nadia Hussain', 'manager.lahore@qissa.pk', '0300-7000001', 'ACTIVE', -150),
    user(8, 'BOX_OFFICE', 1, 'Bilal Sheikh', 'boxoffice.lahore@qissa.pk', '0300-7000002', 'ACTIVE', -120),
    user(9, 'MANAGER', 2, 'Omar Farooq', 'manager.karachi@qissa.pk', '0300-7000003', 'ACTIVE', -140),
    user(10, 'CUSTOMER', null, 'Zainab Iqbal', 'zainab.iqbal@example.com', '0302-8889900', 'SUSPENDED', -50)
  ];

  db.genre = ['Action', 'Comedy', 'Drama', 'Horror', 'Sci-Fi', 'Romance', 'Animation', 'Thriller']
    .map((g, i) => ({ genre_id: i + 1, genre_name: g }));

  const M = (id, title, dur, rel, lang, rating, dir, cast, genres, status, art, synopsis) => ({
    movie_id: id, title, duration_minutes: dur, release_date: d(rel), language: lang, content_rating: rating,
    director: dir, cast_members: cast, synopsis, poster_url: null, trailer_url: `https://trailers.qissa.pk/watch/${id}`,
    movie_status: status, created_at: day(rel - 20, 9), _genres: genres, art
  });
  const movies = [
    M(1, 'Midnight Pursuit', 128, -21, 'English', 'PG-13', 'Daniel Ruiz', 'Marcus Hale, Elena Park, Tariq Aziz', [1, 8], 'NOW_SHOWING',
      { motif: 'city', c1: '#7f1d1d', c2: '#1e1b4b' }, 'A retired getaway driver is pulled back into the city\'s underworld for one last night run that will decide who owns the streets.'),
    M(2, 'Laugh Riot', 105, -14, 'Urdu', 'PG', 'Faisal Qureshi', 'Imran Siddiqui, Hina Javed, Nabeel Raza', [2], 'NOW_SHOWING',
      { motif: 'comedy', c1: '#b45309', c2: '#7c2d12' }, 'Three mismatched cousins accidentally take over a failing wedding hall and must save it before the biggest wedding of the season.'),
    M(3, 'Orbit Zero', 142, -35, 'English', 'PG-13', 'Mara Lindqvist', 'Jonah Reyes, Priya Nair, Chen Wei', [5, 1], 'NOW_SHOWING',
      { motif: 'space', c1: '#1e3a8a', c2: '#0f172a' }, 'When a research station loses contact with Earth, a small crew must repair it while something unknown drifts closer.'),
    M(4, 'The Quiet House', 98, -7, 'English', 'R', 'Oliver Grant', 'Lena Ford, Mason Cole, Ruth Abbott', [4, 8], 'NOW_SHOWING',
      { motif: 'house', c1: '#18181b', c2: '#3f3f46' }, 'A family moves into a remote house where the silence seems to listen back. Some doors should stay closed.'),
    M(5, 'Monsoon Letters', 115, -20, 'Urdu', 'PG', 'Sadia Mirza', 'Fawad Anwar, Mahira Shah, Adeel Chaudhry', [3, 6], 'NOW_SHOWING',
      { motif: 'letters', c1: '#0f766e', c2: '#1e293b' }, 'Two strangers exchange letters through a faulty post office for a whole monsoon, falling in love without ever meeting.'),
    M(6, 'Pixel Pals', 92, -28, 'English', 'G', 'Kim Alvarez', 'Voices: Tara Bloom, Leo Park, Dina Ross', [7, 2], 'NOW_SHOWING',
      { motif: 'arcade', c1: '#7e22ce', c2: '#be185d' }, 'A group of forgotten arcade characters escape their machine and race to find a way back before closing time.'),
    M(7, 'Iron Dynasty', 150, 24, 'English', 'PG-13', 'Hiroshi Tanabe', 'Ken Mori, Aiko Sato, Rahul Verma', [1, 3], 'COMING_SOON',
      { motif: 'blades', c1: '#374151', c2: '#92400e' }, 'An epic tale of rival clans, ancient swords and one heir who must unite a divided kingdom.'),
    M(8, 'Last Train Home', 110, 45, 'Urdu', 'PG', 'Ahsan Raza', 'Noman Jaffri, Zara Hashmi', [3], 'COMING_SOON',
      { motif: 'train', c1: '#9a3412', c2: '#0c4a6e' }, 'On the last train of the year, strangers share stories that change their lives forever.'),
    M(9, 'Neon Heist', 119, -120, 'English', 'PG-13', 'Vera Castellanos', 'Dante Moore, Yuki Tan, Omar Haddad', [1, 8], 'ARCHIVED',
      { motif: 'heist', c1: '#be185d', c2: '#312e81' }, 'A crew of specialists plans an impossible robbery in a city made of light.')
  ];
  movies.forEach((m) => { m._genres.forEach((g) => db.movie_genre.push({ movie_id: m.movie_id, genre_id: g })); });
  // `art` is demo-only decoration (generated poster artwork) next to the real columns
  db.movie = movies.map(({ _genres, ...rest }) => rest);

  db.seat_category = [
    { seat_category_id: 1, category_name: 'Standard', price_multiplier: 1.0 },
    { seat_category_id: 2, category_name: 'Premium', price_multiplier: 1.25 },
    { seat_category_id: 3, category_name: 'VIP', price_multiplier: 1.6 }
  ];
  db.screen = [
    { screen_id: 1, cinema_id: 1, screen_name: 'Screen 1', screen_type: 'STANDARD', screen_status: 'ACTIVE', _r: 8, _c: 12 },
    { screen_id: 2, cinema_id: 1, screen_name: 'Screen 2 IMAX', screen_type: 'IMAX', screen_status: 'ACTIVE', _r: 10, _c: 14 },
    { screen_id: 3, cinema_id: 2, screen_name: 'Screen 1 3D', screen_type: '3D', screen_status: 'ACTIVE', _r: 8, _c: 12 },
    { screen_id: 4, cinema_id: 2, screen_name: 'Screen 2 VIP', screen_type: 'VIP', screen_status: 'ACTIVE', _r: 6, _c: 8 },
    { screen_id: 5, cinema_id: 3, screen_name: 'Screen 1', screen_type: 'STANDARD', screen_status: 'ACTIVE', _r: 8, _c: 12 },
    { screen_id: 6, cinema_id: 3, screen_name: 'Screen 2 3D', screen_type: '3D', screen_status: 'ACTIVE', _r: 8, _c: 12 }
  ];
  db.screen.forEach((sc) => {
    generateSeats(sc.screen_id, sc._r, sc._c, sc.screen_type).forEach((s) => insertRaw('seat', s));
    delete sc._r; delete sc._c;
  });

  db.promotion = [
    { promotion_id: 1, promo_code: 'WELCOME10', description: '10% off your booking (up to Rs. 500)', discount_type: 'PERCENT', discount_value: 10, max_discount: 500, min_order_amount: 1000, valid_from: day(-30, 0), valid_to: day(90, 23), usage_limit_total: 500, is_active: 1 },
    { promotion_id: 2, promo_code: 'FAMILY300', description: 'Rs. 300 off when you spend Rs. 3,000 or more', discount_type: 'FLAT', discount_value: 300, max_discount: null, min_order_amount: 3000, valid_from: day(-10, 0), valid_to: day(60, 23), usage_limit_total: 200, is_active: 1 },
    { promotion_id: 3, promo_code: 'STUDENT20', description: '20% student discount (up to Rs. 800)', discount_type: 'PERCENT', discount_value: 20, max_discount: 800, min_order_amount: 800, valid_from: day(-60, 0), valid_to: day(120, 23), usage_limit_total: null, is_active: 1 },
    { promotion_id: 4, promo_code: 'EIDSPECIAL', description: 'Eid festival offer: 25% off (up to Rs. 1,000)', discount_type: 'PERCENT', discount_value: 25, max_discount: 1000, min_order_amount: 1500, valid_from: day(-120, 0), valid_to: day(-45, 23), usage_limit_total: 300, is_active: 1 },
    { promotion_id: 5, promo_code: 'WEEKEND15', description: 'Weekend special: 15% off (paused)', discount_type: 'PERCENT', discount_value: 15, max_discount: 600, min_order_amount: 1200, valid_from: day(-5, 0), valid_to: day(30, 23), usage_limit_total: 100, is_active: 0 }
  ];

  const F = (id, name, category, desc, price, emoji, avail = 'AVAILABLE', stock = 100) =>
    ({ food_item_id: id, item_name: name, category, description: desc, current_price: price, stock_quantity: stock, availability_status: avail, emoji });
  db.food_item = [
    F(1, 'Salted Popcorn (Large)', 'SNACKS', 'Freshly popped, lightly salted', 650, '🍿'),
    F(2, 'Caramel Popcorn', 'SNACKS', 'Sweet caramel-coated popcorn', 750, '🍯'),
    F(3, 'Nachos with Cheese', 'SNACKS', 'Crispy nachos with warm cheese dip', 600, '🧀'),
    F(4, 'French Fries', 'SNACKS', 'Golden fries with ketchup', 400, '🍟'),
    F(5, 'Chicken Burger', 'MEALS', 'Grilled chicken patty, lettuce and house sauce', 700, '🍔'),
    F(6, 'Chicken Wrap', 'MEALS', 'Tortilla wrap with grilled chicken and veggies', 650, '🌯'),
    F(7, 'Soft Drink (500ml)', 'DRINKS', 'Chilled cola, lemon-lime or orange', 250, '🥤'),
    F(8, 'Iced Coffee', 'DRINKS', 'Cold brew with milk and ice', 450, '☕'),
    F(9, 'Mineral Water', 'DRINKS', 'Still water, 500ml', 120, '💧'),
    F(10, 'Chocolate Brownie', 'DESSERTS', 'Warm fudge brownie', 380, '🍫'),
    F(11, 'Ice Cream Cup', 'DESSERTS', 'Two scoops with toppings', 300, '🍨'),
    F(12, 'Popcorn + 2 Drinks Combo', 'COMBOS', 'Large popcorn with two soft drinks', 1050, '🎬')
  ];

  // reviews (one per customer per movie)
  const REV = [
    [1, 1, 5, 'Edge-of-the-seat from the first minute. The chase scenes are huge on IMAX.'],
    [1, 2, 4, 'Great action, a bit long in the middle but a strong finish.'],
    [3, 1, 5, 'Beautiful visuals and a genuinely tense story. Best sci-fi of the year.'],
    [3, 3, 4, 'Loved the sound design. Worth seeing in the biggest screen you can find.'],
    [2, 2, 5, 'We laughed all the way through. Perfect family outing.'],
    [2, 4, 4, 'Funny and warm. The wedding hall scenes are hilarious.'],
    [5, 4, 5, 'A lovely, gentle story. Cried a little at the end.'],
    [5, 2, 4, 'Wonderful performances and music.'],
    [6, 5, 5, 'My kids adored it! Plenty of jokes for parents too.'],
    [4, 3, 3, 'Scary atmosphere but the ending felt rushed.'],
    [4, 5, 4, 'Properly creepy. Don\'t watch alone.']
  ];
  REV.forEach(([mv, u, rating, text], i) => insertRaw('movie_review', {
    movie_id: mv, user_id: u, rating, review_text: text, created_at: day(-(18 - i), 20)
  }));

  // showtimes: one week of history + one week ahead
  for (let off = -29; off <= 6; off++) genDay(new Date(n.getFullYear(), n.getMonth(), n.getDate() + off));

  seedAudit();
  seeding = false;
  return db;
}

function seedAudit() {
  const n = now();
  const day = (off, h) => fmtDT(new Date(n.getFullYear(), n.getMonth(), n.getDate() + off, h, 15));
  const rows = [
    [6, 'LOGIN', 'user_account', 6, null, null, -3, 9], [6, 'CREATE', 'movie', 4, null, { title: 'The Quiet House', movie_status: 'NOW_SHOWING' }, -9, 10],
    [6, 'CREATE', 'promotion', 2, null, { promo_code: 'FAMILY300' }, -10, 11], [7, 'CREATE', 'showtime', 120, null, { screen_id: 1, movie_id: 3 }, -6, 12],
    [7, 'UPDATE', 'food_item', 10, { availability_status: 'AVAILABLE' }, { availability_status: 'UNAVAILABLE' }, -4, 15],
    [6, 'UPDATE', 'promotion', 5, { is_active: 1 }, { is_active: 0 }, -2, 16], [9, 'LOGIN', 'user_account', 9, null, null, -1, 8],
    [6, 'UPDATE', 'movie', 7, { movie_status: 'ARCHIVED' }, { movie_status: 'COMING_SOON' }, -1, 17]
  ];
  rows.forEach(([u, a, e, id, o, nw, off, h]) => insertRaw('audit_log', {
    user_id: u, action: a, entity_name: e, entity_id: String(id), old_value: o ? JSON.stringify(o) : null, new_value: nw ? JSON.stringify(nw) : null, ip_address: '192.168.1.' + (10 + u), created_at: day(off, h)
  }));
}

/* ------------------------------------------------------------ load/reset */
function ensureFutureShowtimes() {
  if (data.meta && data.meta.showtimes_remote) return; // the server owns the timetable
  const n = now();
  for (let off = 0; off <= 6; off++) genDay(new Date(n.getFullYear(), n.getMonth(), n.getDate() + off));
}
function syncShowStatus() {
  const n = now();
  data.showtime.forEach((s) => { if (s.show_status === 'ON_SALE' && parseDT(s.end_time) < n) s.show_status = 'COMPLETED'; });
}
export function init() {
  if (data) return;
  try {
    const raw = typeof localStorage !== 'undefined' ? localStorage.getItem(KEY) : null;
    if (raw) { data = JSON.parse(raw); if (data.meta?.version !== VERSION) data = null; }
  } catch { data = null; }
  if (!data) { buildSeed(); persist(); }
  seeding = true;
  ensureFutureShowtimes();
  syncShowStatus();
  seeding = false;
  expireHolds();
  persist();
}
export function resetDemoData() {
  try { if (typeof localStorage !== 'undefined') { localStorage.removeItem(KEY); localStorage.removeItem(SESSION_KEY); localStorage.removeItem('qissa_cart'); clearToken(); } } catch { /* ignore */ }
  data = null; init();
  version += 1; listeners.forEach((fn) => fn());
}

/* ------------------------------------------------------------ pricing */
export function priceMap(showId) {
  const m = {};
  data.showtime_price.filter((p) => p.showtime_id === Number(showId)).forEach((p) => { m[p.seat_category_id] = p.price; });
  return m;
}
/* ------------------------------------------------------------ availability */
/** Seats that cannot be picked: confirmed/held reservations (+ demo filler so maps look lived-in). */
export function takenSeats(showId, exceptBookingId = null) {
  // the server's list of taken seats (loadTakenSeats), plus the seats of the bookings kept in the browser
  const set = new Set(takenCache.get(Number(showId)) || []);
  for (const bs of data.booking_seat) {
    if (bs.showtime_id === Number(showId) && (bs.seat_status === 'HELD' || bs.seat_status === 'CONFIRMED') && bs.booking_id !== exceptBookingId) set.add(bs.seat_id);
  }
  if (exceptBookingId) {
    // the customer's own held seats stay selectable in their own seat map
    data.booking_seat.forEach((bs) => { if (bs.booking_id === exceptBookingId) set.delete(bs.seat_id); });
  }
  return set;
}
/** Seat ids the server reported as taken for a show (not stored in the browser: it goes stale in seconds). */
const takenCache = new Map();
export function setTakenSeats(showId, seatIds) {
  takenCache.set(Number(showId), seatIds.map(Number));
  version += 1; listeners.forEach((fn) => fn());
}
export function availability(show) {
  const capacity = data.seat.filter((s) => s.screen_id === show.screen_id && s.seat_status === 'ACTIVE').length;
  // lists use the per-show count from the timetable; the seat page has the exact list
  const taken = takenCache.has(show.showtime_id) ? takenSeats(show.showtime_id).size : (show.taken_seats || 0);
  const free = Math.max(0, capacity - taken);
  return { capacity, taken, free, pct: capacity ? Math.round((taken / capacity) * 100) : 0 };
}
export function isBookable(show, { staff = false } = {}) {
  if (!show || show.show_status !== 'ON_SALE') return false;
  const start = parseDT(show.start_time);
  return staff ? addMinutes(start, 20) > now() : start > now();
}

/* ------------------------------------------------------------ promotions */
export function promoDiscount(p, amount) {
  if (!p || amount < p.min_order_amount) return 0;
  let v = p.discount_type === 'PERCENT' ? Math.round((amount * p.discount_value) / 100) : p.discount_value;
  if (p.max_discount != null) v = Math.min(v, p.max_discount);
  return Math.min(v, amount);
}
export function promoStatus(p) {
  const n = now();
  if (!p.is_active) return 'PAUSED';
  if (parseDT(p.valid_to) < n) return 'EXPIRED';
  if (parseDT(p.valid_from) > n) return 'SCHEDULED';
  if (p.usage_limit_total != null && promoUsage(p.promotion_id) >= p.usage_limit_total) return 'EXHAUSTED';
  return 'ACTIVE';
}
export function promoUsage(promotionId) {
  const p = data.promotion.find((x) => x.promotion_id === promotionId);
  if (p && p.used_count != null) return p.used_count; // counted by the database (admin / manager list)
  return data.booking.filter((b) => b.promotion_id === promotionId && (b.booking_status === 'CONFIRMED' || b.booking_status === 'PENDING')).length;
}
/* ------------------------------------------------------------ bookings */
export function expireHolds() {
  const n = now();
  let changed = false;
  data.booking.forEach((b) => {
    if (b.booking_status === 'PENDING' && b.payment_deadline && parseDT(b.payment_deadline) < n) {
      b.booking_status = 'EXPIRED';
      data.booking_seat.forEach((s) => { if (s.booking_id === b.booking_id && s.seat_status === 'HELD') { s.seat_status = 'EXPIRED'; s.hold_expires_at = null; } });
      data.food_order.forEach((o) => { if (o.booking_id === b.booking_id && o.order_status === 'PLACED') o.order_status = 'CANCELLED'; });
      changed = true;
    }
  });
  if (changed && !seeding) save();
  return changed;
}

export function refundableTotal(b) {
  const paid = data.payment.filter((p) => p.booking_id === b.booking_id && p.payment_type === 'PAYMENT' && p.payment_status === 'SUCCESS').reduce((a, p) => a + p.amount, 0);
  const refunded = data.payment.filter((p) => p.booking_id === b.booking_id && p.payment_type === 'REFUND' && p.payment_status === 'SUCCESS').reduce((a, p) => a + p.amount, 0);
  return { paid, refunded, net: paid - refunded };
}
export function canCancel(b, { staff = false } = {}) {
  if (b.booking_status === 'PENDING') return { ok: true, refund: 0 };
  if (b.booking_status !== 'CONFIRMED') return { ok: false, reason: 'This booking is not active.' };
  const tickets = ticketsOf(b.booking_id);
  if (tickets.some((t) => t.ticket_status === 'USED')) return { ok: false, reason: 'Tickets have already been used.' };
  const show = get('showtime', b.showtime_id);
  const cutoff = addMinutes(parseDT(show.start_time), -CANCEL_CUTOFF_HOURS * 60);
  if (!staff && now() > cutoff) return { ok: false, reason: `Free cancellation closes ${CANCEL_CUTOFF_HOURS} hours before the show.` };
  if (staff && now() > parseDT(show.end_time)) return { ok: false, reason: 'The show has already finished.' };
  return { ok: true, refund: refundableTotal(b).net };
}
/* ------------------------------------------------------------ tickets / check-in */
export function ticketsOf(bookingId) {
  const ids = new Set(data.booking_seat.filter((s) => s.booking_id === bookingId).map((s) => s.booking_seat_id));
  return data.ticket.filter((t) => ids.has(t.booking_seat_id));
}
export function lookupTicket(codeOrRef) {
  const code = String(codeOrRef || '').trim().toUpperCase().replace(/\s+/g, '');
  if (!code) return null;
  const t = data.ticket.find((x) => x.ticket_code === code);
  if (!t) return null;
  const bs = get('booking_seat', t.booking_seat_id);
  const booking = get('booking', bs.booking_id);
  const show = get('showtime', booking.showtime_id);
  return { ticket: t, bs, booking, seat: get('seat', bs.seat_id), show, movie: get('movie', show.movie_id), screen: get('screen', show.screen_id), cinema: get('cinema', get('screen', show.screen_id).cinema_id) };
}
/* ------------------------------------------------------------ reviews */
export function canReview(userId, movieId) {
  if (!userId) return { ok: false, reason: 'Log in to write a review.' };
  if (data.movie_review.some((r) => r.movie_id === Number(movieId) && r.user_id === userId)) return { ok: false, reason: 'You have already reviewed this movie.' };
  const hasBooking = data.booking.some((b) => b.user_id === userId && b.booking_status === 'CONFIRMED' && get('showtime', b.showtime_id).movie_id === Number(movieId));
  if (!hasBooking) return { ok: false, reason: 'Only customers with a confirmed booking for this movie can review it.' };
  return { ok: true };
}
const seatsOf = (screenId) => data.seat.filter((s) => s.screen_id === Number(screenId));
export const q = {
  movies: () => data.movie,
  movie: (id) => get('movie', id),
  genres: () => data.genre,
  genresOf: (movieId) => data.movie_genre.filter((g) => g.movie_id === Number(movieId)).map((g) => get('genre', g.genre_id)).filter(Boolean),
  ratingOf(movieId) {
    const rs = data.movie_review.filter((r) => r.movie_id === Number(movieId));
    const dist = [0, 0, 0, 0, 0];
    rs.forEach((r) => { dist[r.rating - 1] += 1; });
    return { avg: rs.length ? rs.reduce((a, r) => a + r.rating, 0) / rs.length : 0, count: rs.length, dist };
  },
  reviewsOf: (movieId) => data.movie_review.filter((r) => r.movie_id === Number(movieId)).sort((a, b) => b.created_at.localeCompare(a.created_at)).map((r) => ({ ...r, user: r.reviewer_name ? { full_name: r.reviewer_name } : get('user_account', r.user_id) })),
  cinemas: () => data.cinema,
  cinema: (id) => get('cinema', id),
  screens: () => data.screen,
  screen: (id) => get('screen', id),
  screensOf: (cinemaId) => data.screen.filter((s) => s.cinema_id === Number(cinemaId)),
  cinemaOfScreen: (screenId) => get('cinema', get('screen', screenId).cinema_id),
  seatsOf,
  capacity: (screenId) => seatsOf(screenId).filter((s) => s.seat_status === 'ACTIVE').length,
  seatCategories: () => data.seat_category,
  seatCategory: (id) => get('seat_category', id),
  showtimes: () => data.showtime,
  showtime: (id) => get('showtime', id),
  showFull(id) {
    const show = get('showtime', id);
    if (!show) return null;
    const screen = get('screen', show.screen_id);
    return { show, movie: get('movie', show.movie_id), screen, cinema: get('cinema', screen.cinema_id), prices: priceMap(show.showtime_id), availability: availability(show) };
  },
  minPrice: (showId) => Math.min(...Object.values(priceMap(showId))),
  promotions: () => data.promotion,
  food: () => data.food_item,
  foodItem: (id) => get('food_item', id),
  users: () => data.user_account,
  user: (id) => get('user_account', id),
  bookings: () => data.booking,
  booking: (id) => get('booking', id),
  bookingByRef: (ref) => data.booking.find((b) => b.booking_reference === String(ref).toUpperCase()),
  bookingsOfUser: (userId) => data.booking.filter((b) => b.user_id === userId),
  payments: () => data.payment,
  paymentsOf: (bookingId) => data.payment.filter((p) => p.booking_id === bookingId),
  foodOrders: () => data.food_order,
  auditLog: () => data.audit_log,
  bookingFull(b) {
    if (!b) return null;
    const show = get('showtime', b.showtime_id);
    const screen = get('screen', show.screen_id);
    const seats = data.booking_seat.filter((s) => s.booking_id === b.booking_id).map((bs) => ({
      bs, seat: get('seat', bs.seat_id), category: get('seat_category', get('seat', bs.seat_id).seat_category_id), ticket: data.ticket.find((t) => t.booking_seat_id === bs.booking_seat_id) || null
    }));
    const foodOrders = data.food_order.filter((o) => o.booking_id === b.booking_id).map((order) => ({
      order, lines: data.order_detail.filter((d) => d.food_order_id === order.food_order_id).map((detail) => ({ detail, item: get('food_item', detail.food_item_id) }))
    }));
    return {
      booking: b, show, movie: get('movie', show.movie_id), screen, cinema: get('cinema', screen.cinema_id), user: b.user_id ? get('user_account', b.user_id) : null,
      seller: b.sold_by_user_id ? get('user_account', b.sold_by_user_id) : null, promo: b.promotion_id ? get('promotion', b.promotion_id) : null,
      seats, activeSeats: seats.filter((s) => s.bs.seat_status === 'HELD' || s.bs.seat_status === 'CONFIRMED'), foodOrders,
      payments: data.payment.filter((p) => p.booking_id === b.booking_id).sort((a, c) => a.created_at.localeCompare(c.created_at)), money: refundableTotal(b)
    };
  }
};

/* ------------------------------------------------------------ auth */
export const auth = {
  current() {
    try {
      const id = typeof localStorage !== 'undefined' ? localStorage.getItem(SESSION_KEY) : null;
      return id ? get('user_account', id) || null : null;
    } catch { return null; }
  },
  /** Copy a user returned by the API into the local table (no session change). */
  mirror(user) { upsertUser(user); save(); return get('user_account', user.user_id); },
  /** Make an API user the signed-in user of this browser. */
  startSession(user) {
    upsertUser(user);
    localStorage.setItem(SESSION_KEY, String(user.user_id));
    save();
    return get('user_account', user.user_id);
  },
  endSession() { localStorage.removeItem(SESSION_KEY); version += 1; listeners.forEach((fn) => fn()); }
};

/** Local copy of a user_account row from the API (the password never leaves the server). */
function upsertUser(u) {
  const row = {
    role: u.role, cinema_id: u.cinema_id ?? null, full_name: u.full_name, email: u.email, phone: u.phone ?? null,
    account_status: u.account_status, created_at: u.created_at, last_login_at: u.last_login_at ?? null
  };
  const existing = get('user_account', u.user_id);
  if (existing) Object.assign(existing, row);
  else insertRaw('user_account', { user_id: u.user_id, ...row, password_hash: '(stored on the server)' });
}
/** Mirror a whole list of API users (admin Users page). */
export function syncUsers(rows) { rows.forEach(upsertUser); save(); }

/* Module 2 - movie catalogue (genre, movie, movie_genre, movie_review) lives in MySQL.
   The public pages read it from the local copy below, which syncCatalogue() refreshes from the API. */
const POSTER_ART = [
  { motif: 'city', c1: '#7f1d1d', c2: '#1e1b4b' }, { motif: 'space', c1: '#1e3a8a', c2: '#0f172a' }, { motif: 'letters', c1: '#0f766e', c2: '#1e293b' },
  { motif: 'arcade', c1: '#7e22ce', c2: '#be185d' }, { motif: 'blades', c1: '#374151', c2: '#92400e' }, { motif: 'heist', c1: '#be185d', c2: '#312e81' },
  { motif: 'comedy', c1: '#b45309', c2: '#7c2d12' }, { motif: 'house', c1: '#18181b', c2: '#3f3f46' }, { motif: 'train', c1: '#9a3412', c2: '#0c4a6e' }
];
export function syncCatalogue({ genres, movies, movie_genres: links, reviews }) {
  const oldArt = new Map(data.movie.map((m) => [m.movie_id, m.art]));
  const oldMovies = data.movie;
  data.genre = genres.map((g) => ({ genre_id: g.genre_id, genre_name: g.genre_name }));
  data.movie = movies.map((m) => ({ ...m, art: oldArt.get(m.movie_id) || POSTER_ART[(m.movie_id - 1) % POSTER_ART.length] }));
  // Showtimes are still local demo data: keep any movie they point at so those pages never break.
  const known = new Set(data.movie.map((m) => m.movie_id));
  oldMovies.forEach((m) => {
    if (!known.has(m.movie_id) && data.showtime.some((s) => s.movie_id === m.movie_id)) { data.movie.push(m); known.add(m.movie_id); }
  });
  data.movie_genre = links.map((l) => ({ movie_id: l.movie_id, genre_id: l.genre_id }));
  data.movie_review = reviews.map((r) => ({
    review_id: r.review_id, movie_id: r.movie_id, user_id: r.user_id, rating: r.rating, review_text: r.review_text,
    created_at: r.created_at, reviewer_name: r.reviewer_name
  }));
  save();
}

/* Module 3 - cinemas, screens and seats (cinema, screen, seat_category, seat) live in MySQL. */
export function syncVenues({ cinemas, screens, seat_categories: categories, seats }) {
  const oldScreens = data.screen, oldSeats = data.seat, oldCinemas = data.cinema;
  data.cinema = cinemas.map((c) => ({ ...c }));
  data.screen = screens.map((s) => ({ ...s }));
  data.seat_category = categories.map((c) => ({ ...c, price_multiplier: Number(c.price_multiplier) }));
  data.seat = seats.map((s) => ({ ...s }));
  // Showtimes are still local demo data: keep any screen (and its seats) they point at so those pages never break.
  const known = new Set(data.screen.map((s) => s.screen_id));
  oldScreens.forEach((s) => {
    if (!known.has(s.screen_id) && data.showtime.some((x) => x.screen_id === s.screen_id)) {
      data.screen.push(s); known.add(s.screen_id);
      data.seat.push(...oldSeats.filter((x) => x.screen_id === s.screen_id));
      if (!data.cinema.some((c) => c.cinema_id === s.cinema_id)) data.cinema.push(...oldCinemas.filter((c) => c.cinema_id === s.cinema_id));
    }
  });
  save();
}
export function screenHasLocalShowtimes(screenId) {
  return data.showtime.some((s) => s.screen_id === Number(screenId));
}

/* Module 4 - showtimes and prices (showtime, showtime_price) live in MySQL. */
export function syncShowtimes({ showtimes, prices }) {
  adoptRemoteBookings(); // the demo bookings must go before the demo shows they point at are dropped
  const oldShows = data.showtime, oldPrices = data.showtime_price;
  data.showtime = showtimes.map((s) => ({ ...s, base_price: Number(s.base_price) }));
  data.showtime_price = prices.map((p) => ({ showtime_id: p.showtime_id, seat_category_id: p.seat_category_id, price: Number(p.price) }));
  // Bookings are still local demo data: keep the shows they point at (and their prices) so those pages never break.
  const known = new Set(data.showtime.map((s) => s.showtime_id));
  const booked = new Set(data.booking.map((b) => b.showtime_id));
  oldShows.forEach((s) => {
    if (!known.has(s.showtime_id) && booked.has(s.showtime_id)) {
      data.showtime.push(s); known.add(s.showtime_id);
      data.showtime_price.push(...oldPrices.filter((p) => p.showtime_id === s.showtime_id));
    }
  });
  data.meta.showtimes_remote = true; // the timetable now comes from the server: stop generating local days
  save();
}


/* Module 5 - promotions live in MySQL. Customers receive the codes usable right now, staff receive every code. */
export function syncPromotions({ promotions }) {
  const old = data.promotion;
  const num = (v) => (v == null ? null : Number(v));
  data.promotion = promotions.map((p) => ({
    promotion_id: p.promotion_id, promo_code: p.promo_code, description: p.description, discount_type: p.discount_type,
    discount_value: Number(p.discount_value), max_discount: num(p.max_discount), min_order_amount: Number(p.min_order_amount),
    valid_from: p.valid_from, valid_to: p.valid_to, usage_limit_total: p.usage_limit_total == null ? null : Number(p.usage_limit_total),
    is_active: Number(p.is_active), used_count: p.used_count == null ? undefined : Number(p.used_count) // used_count: staff list only
  }));
  // Bookings are still local demo data: keep the codes they used so those pages never break.
  const known = new Set(data.promotion.map((p) => p.promotion_id));
  const used = new Set(data.booking.map((b) => b.promotion_id).filter(Boolean));
  old.forEach((p) => { if (!known.has(p.promotion_id) && used.has(p.promotion_id)) data.promotion.push(p); });
  save();
}

/* Module 6 - bookings (booking, booking_seat, ticket, payment, food_order, order_detail) live in MySQL.
   The browser only keeps a copy of the bookings the signed-in user may see: a customer's own, or the list of
   the staff member's cinema. The copy is emptied when the user signs out. */
const BOOKING_TABLES = ['booking', 'booking_seat', 'ticket', 'payment', 'food_order', 'order_detail'];
/** The first time the server is reachable the demo bookings stored in this browser are discarded for good. */
function adoptRemoteBookings() {
  if (data.meta.bookings_remote) return;
  BOOKING_TABLES.forEach((t) => { data[t] = []; });
  data.meta.bookings_remote = true;
}
export function purgeBookings() {
  // nothing from the server is stored yet, or the copy is already empty
  if (!data.meta.bookings_remote || (!data.booking.length && !data.booking_seat.length && !data.payment.length)) { takenCache.clear(); return; }
  BOOKING_TABLES.forEach((t) => { data[t] = []; });
  takenCache.clear();
  save();
}
const money2 = (v) => (v == null ? v : Number(v));
/** A user the server told us about only by name (customers of a booking, the cashier of a counter sale). */
function stubUser(id, name, email, role) {
  if (!id || !name || get('user_account', id)) return;
  insertRaw('user_account', {
    user_id: id, role, cinema_id: null, full_name: name, email: email || '', phone: null, account_status: 'ACTIVE',
    created_at: fmtDT(now()), last_login_at: null, password_hash: '(stored on the server)'
  });
}
/**
 * Copy a bookings bundle from the API into the local tables.
 *  replaceAll = true  -> the bundle is the complete list the user may see (login, refresh)
 *  replaceAll = false -> a few bookings changed (hold, pay, cancel): only those are refreshed
 */
export function syncBookings(bundle, { replaceAll = false } = {}) {
  adoptRemoteBookings();
  if (replaceAll) BOOKING_TABLES.forEach((t) => { data[t] = []; });

  // shows (and their prices) of bookings that are older than the public timetable
  (bundle.showtimes || []).forEach((s) => {
    if (!get('showtime', s.showtime_id)) data.showtime.push({ ...s, base_price: Number(s.base_price) });
  });
  (bundle.showtime_prices || []).forEach((p) => {
    if (!data.showtime_price.some((x) => x.showtime_id === p.showtime_id && x.seat_category_id === p.seat_category_id)) {
      data.showtime_price.push({ showtime_id: p.showtime_id, seat_category_id: p.seat_category_id, price: Number(p.price) });
    }
  });

  const ids = new Set(bundle.bookings.map((b) => b.booking_id));
  const orderIds = new Set(data.food_order.filter((o) => ids.has(o.booking_id)).map((o) => o.food_order_id));
  const seatIds = new Set(data.booking_seat.filter((s) => ids.has(s.booking_id)).map((s) => s.booking_seat_id));
  data.booking = data.booking.filter((b) => !ids.has(b.booking_id));
  data.booking_seat = data.booking_seat.filter((s) => !ids.has(s.booking_id));
  data.ticket = data.ticket.filter((t) => !seatIds.has(t.booking_seat_id));
  data.payment = data.payment.filter((p) => !ids.has(p.booking_id));
  data.food_order = data.food_order.filter((o) => !ids.has(o.booking_id));
  data.order_detail = data.order_detail.filter((d) => !orderIds.has(d.food_order_id));

  bundle.bookings.forEach((b) => {
    stubUser(b.user_id, b.customer_name, b.customer_email, 'CUSTOMER');
    stubUser(b.sold_by_user_id, b.seller_name, '', 'BOX_OFFICE');
    const { customer_name, customer_email, seller_name, ...row } = b; // eslint-disable-line no-unused-vars
    data.booking.push({
      ...row, ticket_subtotal: money2(b.ticket_subtotal), food_subtotal: money2(b.food_subtotal),
      discount_amount: money2(b.discount_amount), total_amount: money2(b.total_amount)
    });
  });
  bundle.booking_seats.forEach((s) => data.booking_seat.push({ ...s, seat_price: money2(s.seat_price) }));
  bundle.tickets.forEach((t) => data.ticket.push({ ...t }));
  bundle.payments.forEach((p) => data.payment.push({ ...p, amount: money2(p.amount) }));
  bundle.food_orders.forEach((o) => data.food_order.push({ ...o, total_amount: money2(o.total_amount) }));
  bundle.order_details.forEach((d) => data.order_detail.push({ ...d, unit_price: money2(d.unit_price), line_total: money2(d.line_total) }));
  save();
}

/* Module 8 - the food menu (food_item) lives in MySQL. Everybody receives the whole menu (sold-out items included);
   staff also receive units_sold. */
export function syncFood({ food }) {
  data.food_item = food.map((f) => ({
    food_item_id: f.food_item_id, item_name: f.item_name, category: f.category, description: f.description || '',
    emoji: f.emoji || '🍽️', current_price: Number(f.current_price),
    stock_quantity: f.stock_quantity != null ? Number(f.stock_quantity) : (f.availability_status === 'AVAILABLE' ? 100 : 0),
    availability_status: f.availability_status,
    ...(f.units_sold != null ? { units_sold: Number(f.units_sold) } : {})
  }));
  save();
}

/** Movies that local showtimes (not connected yet) still point at cannot be deleted. */
export function movieHasLocalShowtimes(movieId) {
  return data.showtime.some((s) => s.movie_id === Number(movieId));
}

export function forgetUser(userId) {
  data.user_account = data.user_account.filter((x) => x.user_id !== Number(userId));
  save();
}

init();
