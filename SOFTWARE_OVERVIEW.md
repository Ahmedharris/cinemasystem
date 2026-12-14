# QISSA: Cinema Management & Online Ticket Booking System

A complete overview of the software: what it is, who uses it, what it does, how it is built and how it runs.
(For the database in depth see `database/DB_GUIDE.md`. For every SQL query see `database/queries.sql`.)

---------------------------------------------------------------------

## 1. What is it?

QISSA is a web application for a chain of cinemas. It has two sides:

* **Customer website**: people find a movie, choose a show, pick seats on a seat map, order food in advance, pay
  and receive an e-ticket with a QR code. They can also cancel and get a refund, and rate movies they have seen.
* **Staff console** (`#/admin`): the people who run the cinemas manage movies, shows, prices, seats, promotions, food,
  sell tickets at the counter, scan tickets at the door and read sales reports.

It is a database-centred project: the heart of the system is a relational schema of **20 tables** (MySQL / MariaDB)
and a REST API (Laravel) in which **every database operation is written as a plain SQL query** in the controllers
(no ORM), so every query can be read, explained and tested.

Demo setting: the chain "QISSA" with three branches: Gulberg (Lahore), DHA (Karachi) and F-7 (Islamabad), six screens
(Standard, IMAX, 3D, VIP), 17 movies, and a month of sample sales for the reports.

## 2. The problem it solves

| Without the system | With QISSA |
|---|---|
| Customers queue at the counter to learn what is on and which seats are free | They browse shows and see a live seat map from home |
| Two people can be sold the same seat | The database makes double booking impossible |
| Unpaid reservations block seats forever | Seats are held for 10 minutes, then released automatically |
| Cancellations and refunds are manual | Cancel until 2 hours before the show, automatic refund to the original method |
| Managers do not know occupancy or revenue | Dashboard and reports are computed from the live data |
| Nobody knows who changed what | Every staff write is saved in an audit log |

## 3. Who uses it (roles)

| Role | What they can do |
|---|---|
| **Customer** | Register / log in, browse, book seats, pre-order food, use promo codes, pay, view and cancel bookings, download tickets, write reviews, edit profile |
| **Box office** | Counter (walk-in) sales, ticket look-up and check-in, view the bookings of their own cinema |
| **Manager** | Everything operational for their own cinema: movies, showtimes, promotions, food menu and orders, payments, reports |
| **Admin** | Everything for all branches: plus users and staff, cinemas, screens and seat layouts, seat-category prices, audit log |

Access is enforced on the server (not only hidden in the screens): each API route lists the roles that may call it,
and managers / box office staff can only see and change data of their own cinema.

## 4. Features

### 4.1 Customer website
* **Home**: banner, now showing and coming soon, offers.
* **Movies**: list with search (title, director, cast), filters (status, genre, language, age rating) and sorting, details page with synopsis, cast, trailer window,
  reviews and the shows grouped by date and cinema.
* **Seat selection**: seat map of the real screen with Standard / Premium / VIP seats, taken seats greyed out,
  "best available" suggestion, maximum 8 seats, a countdown for the 10-minute hold.
* **Food pre-order**: menu by category (snacks, meals, drinks, desserts, combos), quantities, added to the booking.
* **Checkout**: promo code, price summary (tickets, food, discount, total), payment by card / Easypaisa / JazzCash
  (simulated gateway).
* **E-ticket**: one ticket per seat with a QR code and a booking reference.
* **My bookings**: upcoming and past, cancel with automatic refund (free until 2 hours before the show).
* **Reviews**: 1-5 stars and a comment, only after a confirmed booking for that movie.
* **Account**: register, log in, forgot / reset password, change password, edit profile.
* **Information pages**: cinemas, offers, food menu, help.

### 4.2 Staff console
| Page | Purpose |
|---|---|
| Dashboard | today's tickets, revenue and food sales, last 7 days chart, top movies and customers, recent bookings, today's shows with occupancy |
| Counter sale (POS) | sell tickets to walk-in guests: pick show and seats, add food, take cash/card, print the tickets |
| Ticket check-in | enter or scan a ticket code or booking reference; marks the ticket USED so it cannot be reused |
| Bookings | search and filter all bookings of the cinema, view details, cancel |
| Movies | movie CRUD, genres, remove reviews |
| Showtimes | schedule a show (movie, screen, time, languages, base price), price per seat category, overlap check, cancel a show (refunds all its bookings) |
| Cinemas | cinemas, screens, seat-layout editor, seat-category price multipliers |
| Food and orders | menu CRUD, order status: placed -> preparing -> ready -> collected |
| Promotions | promo codes (percent or flat, caps, minimum order, validity, usage limit) with usage counts |
| Payments | ledger of payments and refunds with totals and a split by method |
| Users and staff | create accounts, set role and branch, suspend, reset password |
| Reports | revenue, tickets by movie, payment split, top customers, occupancy by start time, promotion usage; CSV export and print |
| Audit log | who did what and when |

## 5. How a booking works (end to end)

```text
Customer picks a show
   -> chooses seats                    booking = PENDING, seats = HELD (10 minute timer)
   -> (optional) adds food             food_order + order_detail rows
   -> (optional) enters a promo code   discount is calculated
   -> pays                             payment = SUCCESS, booking = CONFIRMED, seats = CONFIRMED, tickets issued (VALID)
   -> comes to the cinema              staff check-in: ticket = USED
No payment within 10 minutes           seats = EXPIRED, booking = EXPIRED (seats are free again)
Cancels (up to 2 h before the show)    seats and tickets = CANCELLED, a REFUND payment is recorded, booking = CANCELLED
```

Pricing: seat price = show base price x seat-category multiplier (Standard 1.00, Premium 1.25, VIP 1.60).
Total = tickets + food - discount. Prices are copied onto the booking (snapshot), so later price changes do not alter
old bookings. Revenue = successful payments minus successful refunds.

### Business rules enforced by the back end
* 10-minute seat holds, maximum 8 seats per booking, maximum 3 open holds per customer.
* A seat can never be sold twice for the same show (unique key on an "active" slot + a row lock inside a transaction).
* One ticket per seat; a ticket can be checked in only once.
* Shows on the same screen cannot overlap (database trigger and an application check).
* Promo codes: must be active, in their dates, under the usage limit, and the order must reach the minimum amount.
* A review needs a confirmed booking; one review per customer per movie.
* Deleting data that has history is blocked by foreign keys; bookings are cancelled or expired, never deleted.
* Every sign-in of staff, password change and write by staff is recorded in the audit log.

## 6. Architecture

```text
 Browser (React app)  --HTTP/JSON-->  Laravel API  --SQL-->  MySQL / MariaDB  (database "cinemasystem")
 src/                                 backend/                database/schema.sql
```

| Layer | Technology | Where |
|---|---|---|
| Front end | React 18, Vite 5, Tailwind CSS 4, react-router (hash routes), lucide-react | `src/` (built into `dist/`) |
| API | Laravel 12 (PHP 8.2), JSON REST, token authentication | `backend/` |
| Database | MySQL 8 / MariaDB 10.4 (XAMPP), InnoDB | `database/schema.sql` |
| Tests | Laravel feature tests, 57 tests, run in rolled-back transactions | `backend/tests/` |

Notes:
* **No ORM / no Eloquent models**: queries are written in the controllers with `DB::select / insert / update / delete`.
* **Authentication**: bcrypt passwords; a signed stateless token (HMAC-SHA256, 7 days) sent as a bearer token. The user row
  is read on every request, so suspending an account or changing the password ends old sessions at once.
* **Browser cache**: `src/lib/db.js` is only a read cache in `localStorage`; every change goes to the API. When the API is
  unreachable the pages show an "offline" banner.
* **Payments** are simulated (no real gateway). QR codes and trailer links are placeholders.

### API modules (controllers)
| # | Module | Controller | Tables |
|---|---|---|---|
| 1 | Users and security | `AuthController`, `UserController`, `AuditLogController` | user_account, audit_log, cinema |
| 2 | Movie catalogue | `MovieController` | genre, movie, movie_genre, movie_review |
| 3 | Cinemas, screens, seats | `VenueController` | cinema, screen, seat_category, seat |
| 4 | Showtimes and prices | `ShowtimeController` | showtime, showtime_price |
| 5 | Promotions | `PromotionController` | promotion |
| 6 | Bookings, tickets, check-in | `BookingController`, `TicketController` | booking, booking_seat, ticket, payment |
| 7 | Payments ledger | `PaymentController` | payment |
| 8 | Food menu and orders | `FoodController` | food_item, food_order, order_detail |
| 9 | Dashboard and reports | `ReportController` | all (read only) |

The full endpoint list is in `backend/README.md`.

## 7. Database in one page

20 tables in 6 groups: users (`cinema`, `user_account`, `audit_log`), catalogue (`genre`, `movie`, `movie_genre`,
`movie_review`), infrastructure (`screen`, `seat_category`, `seat`), scheduling (`showtime`, `showtime_price`),
booking and payment (`promotion`, `booking`, `booking_seat`, `ticket`, `payment`), food (`food_item`, `food_order`,
`order_detail`). Also 4 views, 2 triggers and 1 stored procedure.

Spine of the model: `movie -> showtime -> booking -> booking_seat -> ticket`, with `payment` and `food_order` attached to
`booking`, and `screen -> seat` supplying the physical seats. Full details: `database/DB_GUIDE.md`; diagram:
`database/erd.html`.

## 8. How to run it

```text
1. Start Apache and MySQL in XAMPP
2. mysql -u root < database/schema.sql          (once: creates the database and tables)
3. cd backend
   composer install
   copy .env.example .env      then   php artisan key:generate
   php artisan db:seed                          (cinemas, users, movies, screens, timetable, promos, food, sample sales)
   php artisan serve                            (API at http://localhost:8000/api)
4. Front end:  http://localhost/cinemasystem/dist/        (built)      or      npm install, npm run dev  (http://localhost:5173)
5. Optional:   php artisan showtimes:generate --days=7    (creates the standard daily timetable, 4 shows per screen)
               php artisan test                           (runs the 57 feature tests)
```

Demo accounts (password for all: `demo1234`):

| Role | E-mail |
|---|---|
| Admin | admin@qissa.pk |
| Manager (Lahore) | manager.lahore@qissa.pk |
| Manager (Karachi) | manager.karachi@qissa.pk |
| Box office (Lahore) | boxoffice.lahore@qissa.pk |
| Customer | ali.raza@example.com (also sara.khan, hamza.ahmed, ayesha.malik, usman.tariq @example.com) |

Promo codes: `WELCOME10`, `FAMILY300`, `STUDENT20` (active), `EIDSPECIAL` (expired), `WEEKEND15` (paused).

## 9. Project structure

```text
backend/            Laravel API: routes/api.php, app/Http/Controllers, database/seeders, tests
database/           schema.sql, erd.html, queries.sql (all SQL), DB_GUIDE.md, build_erd.cjs
src/                React app: pages/ (customer), pages/admin/ (staff), components/, hooks/, lib/, context/
dist/               production build served by XAMPP
legacy_html/, api/  old prototype / older PHP files, not used by the current app
```

## 10. Limitations and honest notes
* Payments, QR codes and trailers are simulated or placeholders; there is no real payment gateway or e-mail server
  (the forgot-password link is shown in debug mode).
* Seat holds and expiry are enforced when seats are requested (and by the stored procedure); there is no background
  worker running continuously.
* The 8 movies added last (ids 10-17) have estimated duration, rating and genres, and no director, cast or posters.
* The sample sales are random but repeatable demo data.

## 11. Summary in four sentences (for a viva or presentation)

QISSA is a cinema ticketing system with a customer website and a staff console, backed by a 20-table relational database.
Customers choose shows and seats, hold them for ten minutes, add food, pay and get QR tickets; staff schedule shows,
sell at the counter, check people in and read reports. The database guarantees correctness: unique keys and locks prevent
double booking, composite foreign keys keep seats and shows consistent, a trigger blocks overlapping shows, and price
snapshots keep history accurate. All queries are written openly in the Laravel controllers and collected in `queries.sql`.
