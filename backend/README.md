# QISSA backend (Laravel 12 + MySQL)

REST API for the React front end in the parent folder. The database structure is **`../database/schema.sql`**
(20 tables, see `../database/erd.html`). There are no Eloquent models and no migrations on purpose:
every query is written out as SQL in the controllers (`DB::select / insert / update / delete`).

## Set up

```
1. Start MySQL in XAMPP
2. mysql -u root < ../database/schema.sql      (creates the database "cinemasystem" and its 20 tables)
3. composer install
4. copy .env.example .env   &&   php artisan key:generate     (.env already points to MySQL, user root, no password)
5. php artisan db:seed                          (cinemas, accounts, movies, screens, timetable, promos, food, sales history)
6. php artisan serve                            -> http://localhost:8000/api
7. php artisan test                             (feature tests; they roll back everything they write)
```

Demo accounts all use the password `demo1234` (see the root `README.md`).
The React app talks to `http://localhost:8000/api` (change with `VITE_API_URL`).

## Modules

| # | Module | Tables | Controllers | Status |
|---|--------|--------|-------------|--------|
| 1 | Users & security | `user_account`, `audit_log`, `cinema` | `AuthController`, `UserController`, `AuditLogController` | done |
| 2 | Movie catalogue | `genre`, `movie`, `movie_genre`, `movie_review` | `MovieController` | done |
| 3 | Cinemas, screens, seats | `cinema`, `screen`, `seat_category`, `seat` | `VenueController` | done |
| 4 | Showtimes and prices | `showtime`, `showtime_price` | `ShowtimeController` | done |
| 5 | Promotions | `promotion` | `PromotionController` | done |
| 6 | Bookings, tickets, check-in | `booking`, `booking_seat`, `ticket`, `payment` | `BookingController`, `TicketController` | done |
| 7 | Payments ledger | `payment` | `PaymentController` | done |
| 8 | Food menu and orders | `food_item`, `food_order`, `order_detail` | `FoodController` | done |
| 9 | Dashboard and reports | all of the above (read only) | `ReportController` | done |

Everything is a JSON API. Errors look like `{ "message": "...", "errors": { "field": ["..."] } }`.
Write endpoints record who did what in `audit_log`. Managers and box office staff are limited to the cinema they work in.

## Endpoints

Roles: **public** = no sign-in, **signed in** = any account, otherwise the roles listed.

### Module 1 - users

| Method | URL | Who | What |
|--------|-----|-----|------|
| POST | `/api/auth/login` | public | e-mail + password -> `{ token, user }` |
| POST | `/api/auth/register` | public | creates a CUSTOMER -> `{ token, user }` |
| POST | `/api/auth/forgot-password` | public | stores a hashed one-time token (60 min); the link is e-mailed (mail log) |
| POST | `/api/auth/reset-password` | public | `{ email, token, password }` |
| GET | `/api/auth/me` | signed in | current user |
| POST | `/api/auth/logout` | signed in | (stateless, the browser drops the token) |
| PUT | `/api/auth/profile` | signed in | name, phone |
| PUT | `/api/auth/password` | signed in | current + new password -> fresh token |
| GET / POST | `/api/users` | ADMIN | list / create |
| PUT / DELETE | `/api/users/{id}` | ADMIN | update (role, branch, status) / delete (blocked by foreign keys when history exists) |
| POST | `/api/users/{id}/reset-password` | ADMIN | random temporary password, shown once |
| GET | `/api/audit-logs` | ADMIN | latest 1000 audit rows |

### Module 2 - movies

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/catalogue` | public | genres, movies, movie-genre links, reviews |
| POST | `/api/movies/{id}/reviews` | CUSTOMER | one review per movie, only with a confirmed booking for it |
| POST / PUT / DELETE | `/api/movies`, `/api/movies/{id}` | ADMIN, MANAGER | movie CRUD |
| POST / DELETE | `/api/genres`, `/api/genres/{id}` | ADMIN, MANAGER | genre CRUD |
| DELETE | `/api/reviews/{id}` | ADMIN, MANAGER | remove a review |

### Module 3 - cinemas, screens, seats

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/venues` | public | cinemas, screens, seat categories, seats |
| POST / PUT / DELETE | `/api/cinemas`, `/api/cinemas/{id}` | ADMIN | cinema CRUD |
| POST / PUT / DELETE | `/api/screens`, `/api/screens/{id}` | ADMIN | screen CRUD (a new screen gets its seats generated) |
| PUT | `/api/screens/{id}/seats` | ADMIN | save the seat layout |
| PUT | `/api/seat-categories/{id}` | ADMIN | price multiplier of a category |

### Module 4 - showtimes

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/showtimes` | public | shows with their prices and a `taken_seats` count |
| POST / PUT | `/api/showtimes`, `/api/showtimes/{id}` | ADMIN, MANAGER | schedule / edit (overlap check) |
| POST | `/api/showtimes/{id}/cancel` | ADMIN, MANAGER | cancels the show and refunds every booking |

### Module 5 - promotions

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/promotions` | public | codes that can be used right now |
| GET | `/api/promotions/all` | ADMIN, MANAGER | every code with `used_count` |
| POST / PUT / DELETE | `/api/promotions`, `/api/promotions/{id}` | ADMIN, MANAGER | promotion CRUD (a used code cannot be deleted) |

### Module 6 - bookings and tickets

Rules: seats are held for 10 minutes, at most 8 seats per booking and 3 open holds per customer, a seat can never be
sold twice for the same show (unique key + `SELECT ... FOR UPDATE`), free cancellation until 2 hours before the show,
prices are copied onto `booking_seat` when the seat is held, one ticket per seat.

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/showtimes/{id}/taken-seats` | public | seat ids that cannot be picked |
| GET | `/api/bookings/mine` | CUSTOMER | my bookings (bundle, see below) |
| POST | `/api/bookings` | CUSTOMER | hold seats `{ showtime_id, seat_ids }` |
| PUT | `/api/bookings/{id}/seats` | CUSTOMER | change the held seats |
| PUT | `/api/bookings/{id}/food` | CUSTOMER | replace the food pre-order `{ items: { "<food_item_id>": quantity } }` (empty = remove) |
| POST / DELETE | `/api/bookings/{id}/promo` | CUSTOMER | apply / remove a promo code |
| POST | `/api/bookings/{id}/pay` | CUSTOMER | simulated payment `{ method }` (`outcome: FAILED` only while `APP_DEBUG=true`) |
| GET | `/api/bookings/{id}` | signed in | one booking (owner, or staff of that cinema) |
| POST | `/api/bookings/{id}/cancel` | signed in | cancel + automatic refund |
| GET | `/api/bookings` | ADMIN, MANAGER, BOX_OFFICE | bookings of the cinema, with filters |
| POST | `/api/counter/sale` | ADMIN, MANAGER, BOX_OFFICE | box-office sale: hold + food + payment in one step |
| GET | `/api/tickets/{code}` | ADMIN, MANAGER, BOX_OFFICE | look up a ticket or booking reference |
| POST | `/api/tickets/check-in` | ADMIN, MANAGER, BOX_OFFICE | mark a ticket USED |

A booking answer is a *bundle*: `{ bookings, booking_seats, tickets, payments, food_orders, order_details, showtimes, showtime_prices }`.

### Module 7 - payments

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/payments?days=30` | ADMIN, MANAGER | ledger rows (latest 2000), totals (gross / refunds / net / failed) and the split by method |

### Module 8 - food

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/food` | public | the menu (available items) |
| GET | `/api/food/all` | ADMIN, MANAGER | every item with `units_sold` |
| POST / PUT / DELETE | `/api/food`, `/api/food/{id}` | ADMIN, MANAGER | item CRUD (`emoji` column, an item that was ordered cannot be deleted) |
| PUT | `/api/food-orders/{id}/status` | ADMIN, MANAGER | PLACED -> PREPARING -> READY -> COLLECTED |

### Module 9 - dashboard and reports

Every figure is one aggregate query (`COUNT / SUM / AVG`, `GROUP BY`, `HAVING`, sub-queries) in `ReportController`.
Revenue = successful payments minus successful refunds, by payment date. Tickets and food count confirmed bookings only.

| Method | URL | Who | What |
|--------|-----|-----|------|
| GET | `/api/reports/dashboard` | ADMIN, MANAGER, BOX_OFFICE | today's numbers, last 7 days, top lists, recent bookings, today's shows with occupancy |
| GET | `/api/reports/summary?days=30` | ADMIN, MANAGER | the full report (`days=0` = all time): totals, tickets by movie, payment split, top customers, occupancy by start time, promotions |

## Seed data

For a **fresh** database, `php artisan db:seed` runs, in order: `UsersSeeder` (cinemas + demo accounts), `MoviesSeeder`, `VenuesSeeder`
(categories, screens, seats), `ShowtimesSeeder` (the timetable), `PromotionsSeeder`, `FoodSeeder` and `HistorySeeder`.

`HistorySeeder` writes about a month of **sample sales** (bookings, tickets, payments, refunds, food orders) so the
dashboard and reports have something to show. It only runs while the `booking` table is empty and the numbers are the
same on every run. It is demo data: do not run it on a production database (or remove it from `DatabaseSeeder`).

### Add samples to an existing local catalogue

From `backend/`, use `php artisan db:seed --class=DemoDataSeeder` **instead of** the default seeders,
which can overwrite edited movies or screens. This requires the current schema, the original seat
categories, active branches in Lahore, Karachi and Islamabad, and released `NOW_SHOWING` movies.
Run while no one is making bookings. Only `local` and `testing` environments are allowed.

The import adds two screens per city, seats, four daily slots per screen (29 days back to 6 days
ahead), sample purchases, refunds, food orders and reviews. It fills the menu and promotions only
when their respective tables are empty. Sales use the five original demo customers and new
`@demo.qissa.test` reporting accounts, not personal accounts. The new accounts have no shared
demo login. Use an original customer such as `ali.raza@example.com` to see sample bookings.

Sample booking references start with `CMDM` and payment references with `DEMO-`. They count in
dashboard and report totals. All inserts run in one transaction. The `DemoDataSeeder` / `v1`
entry in `audit_log` records the new screen IDs and makes a repeat run a no-op.

## How sign-in works

* Passwords are stored as bcrypt in `user_account.password_hash`.
* The API token is stateless: `base64(payload).HMAC-SHA256(payload, APP_KEY)` with the user id, a 7-day expiry and a
  fingerprint of the password hash (`app/Support/ApiToken.php`). No session table is needed.
* `AuthenticateToken` reads the user from `user_account` on every request, so suspending an account or changing
  its password ends existing sessions immediately. `RequireRole` limits routes to roles (`role:ADMIN`).
* Forgot-password stores only `SHA-256(token)` and an expiry in `reset_token_hash` / `reset_token_expires_at`.
  While `APP_DEBUG=true` the API also returns the link so it can be tested without a mail server.
* Staff sign-ins, password changes/resets and all user changes are written to `audit_log`.

## Tests

`php artisan test` runs the feature tests of every module against the seeded database. Each test runs inside a
transaction that is rolled back, so nothing it writes stays. Run `php artisan db:seed` first.

## Changing the database

1. Edit `../database/schema.sql` and apply the same change to the live database (`ALTER TABLE ...`).
   Example: the food emoji column added in module 8 is
   `ALTER TABLE food_item ADD COLUMN emoji VARCHAR(16) NULL AFTER description;`
2. Regenerate the ERD: `node ../database/build_erd.cjs`
3. Update the seeders / controllers.
