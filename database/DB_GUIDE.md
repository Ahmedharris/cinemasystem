# QISSA Cinema Management & Online Ticketing System: Complete Database Guide

Purpose of this document: everything needed to understand the database of this project, explain it in a viva,
and write queries on it. It is self-contained (you can paste it into ChatGPT and ask for practice questions).

* Database name: `cinemasystem`. Engine InnoDB, charset utf8mb4. MySQL 8 / MariaDB 10.4 (XAMPP).
* 20 tables, 4 views, 2 triggers, 1 stored procedure.
* Files: `database/schema.sql` (structure), `database/queries.sql` (all ~205 queries used by the application,
  grouped by module), `database/erd.html` (diagram), `backend/database/seeders/` (sample data).
* Application: React front end + Laravel REST API. The Laravel code does NOT use an ORM: every query is plain SQL
  written in the controllers (`DB::select / insert / update / delete`).

---------------------------------------------------------------------

## 1. What the system does

A chain of cinemas (QISSA, branches in Lahore, Karachi, Islamabad). Customers browse movies, pick showtimes, choose
seats on a seat map, optionally pre-order food and apply a promo code, then pay and receive a ticket with a code (QR).
Staff run the cinemas: admins manage everything, managers manage their own branch, box-office staff sell tickets at
the counter and check customers in at the door.

### Roles (column `user_account.role`)

| Role | Can do |
|---|---|
| CUSTOMER | register, browse, book seats, pre-order food, pay, cancel, review a movie they have seen |
| BOX_OFFICE | counter sales (walk-in guests), look up a ticket, check-in. Limited to their own cinema |
| MANAGER | movies, showtimes, promotions, food, reports of their own cinema |
| ADMIN | everything: users, cinemas, screens, seats, audit log, all reports |

---------------------------------------------------------------------

## 2. Tables at a glance (20)

| # | Module | Table | One row is... | Rows (approx., seeded) |
|---|---|---|---|---|
| 1 | Users and security | `cinema` | a cinema branch | 3 |
| 2 | | `user_account` | a customer or a staff member | 12 |
| 3 | | `audit_log` | one recorded action (who did what) | grows |
| 4 | Movie catalogue | `genre` | a genre (Action, Drama...) | 8 |
| 5 | | `movie` | a movie | 17 |
| 6 | | `movie_genre` | link movie <-> genre (many-to-many) | ~35 |
| 7 | | `movie_review` | a customer's rating (1-5) of a movie | 11 |
| 8 | Infrastructure | `screen` | a hall inside a cinema | 6 |
| 9 | | `seat_category` | Standard / Premium / VIP and its price multiplier | 3 |
| 10 | | `seat` | one physical seat of a screen | 6 screens x 48-140 seats |
| 11 | Scheduling | `showtime` | a movie screened on a screen at a time | timetable |
| 12 | | `showtime_price` | price of each seat category for one show | 3 per show |
| 13 | Booking and payment | `promotion` | a promo code | ~6 |
| 14 | | `booking` | a customer's order for one show | history |
| 15 | | `booking_seat` | one seat reserved in a booking | history |
| 16 | | `ticket` | the ticket issued for one reserved seat | history |
| 17 | | `payment` | a payment attempt OR a refund | history |
| 18 | Food | `food_item` | a menu item | menu |
| 19 | | `food_order` | the food pre-order attached to a booking | history |
| 20 | | `order_detail` | one line of a food order (item, qty, price) | history |

(The row counts depend on which seeders were run. `php artisan db:seed` fills everything.)

---------------------------------------------------------------------

## 3. Relationships (the ER diagram in words)

Notation: `A 1--N B` means one A has many B (B holds the foreign key).

```text
cinema 1--N user_account        (staff belong to a branch; customers have cinema_id NULL)
cinema 1--N screen
screen 1--N seat
seat_category 1--N seat
user_account 1--N audit_log                          (ON DELETE SET NULL)

movie 1--N movie_genre N--1 genre                    (many-to-many movie <-> genre)
movie 1--N movie_review N--1 user_account            (a user reviews a movie once)

movie  1--N showtime N--1 screen
user_account 1--N showtime                           (created_by)
showtime 1--N showtime_price N--1 seat_category      (composite PK: showtime_id + seat_category_id)

user_account 1--N booking N--1 showtime              (customer = user_id; may be NULL for a walk-in guest)
user_account 1--N booking                            (sold_by_user_id = box-office staff)
promotion 1--N booking                               (at most one promo per booking)
booking 1--N booking_seat N--1 seat                  (booking_seat is the junction booking <-> seat)
showtime 1--N booking_seat
booking_seat 1--1 ticket                             (ticket.booking_seat_id is UNIQUE)
booking 1--N payment                                 (payments and refunds)
booking 1--N food_order 1--N order_detail N--1 food_item
user_account 1--N payment (processed_by), ticket (checked_in_by_user_id)
```

Main "spine" of the system: `movie -> showtime -> booking -> booking_seat -> ticket`, with `payment`
and `food_order` hanging off `booking`, and `screen -> seat` giving the physical seats.

Many-to-many relations (resolved with junction tables):
* movie <-> genre  : `movie_genre`
* booking <-> seat : `booking_seat` (also carries price snapshot, hold expiry, status)
* showtime <-> seat_category : `showtime_price` (carries the price)
* food_order <-> food_item : `order_detail` (carries quantity and price)

---------------------------------------------------------------------

## 4. Table dictionary

`PK` primary key, `FK` foreign key, `UQ` unique, `NN` not null, `CK` check constraint.

### 4.1 `cinema`
| Column | Type | Notes |
|---|---|---|
| cinema_id | INT UNSIGNED AUTO_INCREMENT | PK |
| cinema_name | VARCHAR(120) NN | |
| city | VARCHAR(80) NN | |
| address | VARCHAR(255) NN | |
| contact_number | VARCHAR(30) NN | |
| cinema_status | ENUM('ACTIVE','CLOSED') | default ACTIVE |

UQ (city, cinema_name). Seed: QISSA Gulberg (Lahore), QISSA DHA (Karachi), QISSA F-7 (Islamabad).

### 4.2 `user_account` (customers AND staff in one table)
| Column | Type | Notes |
|---|---|---|
| user_id | INT UNSIGNED AI | PK |
| role | ENUM('CUSTOMER','ADMIN','MANAGER','BOX_OFFICE') | default CUSTOMER |
| cinema_id | INT UNSIGNED NULL | FK -> cinema. Branch of a staff member |
| full_name | VARCHAR(120) NN | |
| email | VARCHAR(150) NN | UQ, used to log in |
| phone | VARCHAR(30) NULL | |
| password_hash | VARCHAR(255) NN | bcrypt hash, never the password |
| account_status | ENUM('ACTIVE','SUSPENDED') | default ACTIVE |
| created_at | DATETIME | default CURRENT_TIMESTAMP |
| last_login_at | DATETIME NULL | |
| reset_token_hash | CHAR(64) NULL | SHA-256 of the forgot-password token |
| reset_token_expires_at | DATETIME NULL | |

CK `ck_user_branch`: `role <> 'CUSTOMER' OR cinema_id IS NULL` (a customer cannot belong to a branch).
Demo accounts (password `demo1234`): admin@qissa.pk (ADMIN), manager.lahore@qissa.pk, boxoffice.lahore@qissa.pk,
manager.karachi@qissa.pk, plus customers.

### 4.3 `audit_log`
audit_id BIGINT PK; user_id FK -> user_account (ON DELETE SET NULL); action VARCHAR(40) (CREATE, UPDATE, DELETE,
LOGIN, REFUND...); entity_name VARCHAR(60); entity_id VARCHAR(40); old_value TEXT; new_value TEXT; ip_address;
created_at. Index (entity_name, entity_id).

### 4.4 `genre`
genre_id PK, genre_name VARCHAR(50) UQ. Seed: Action, Comedy, Drama, Horror, Sci-Fi, Romance, Animation, Thriller.

### 4.5 `movie`
| Column | Type | Notes |
|---|---|---|
| movie_id | INT UNSIGNED AI | PK |
| title | VARCHAR(200) NN | |
| duration_minutes | SMALLINT UNSIGNED NN | CK > 0 |
| release_date | DATE NN | |
| language | VARCHAR(30) NN | |
| content_rating | ENUM('G','PG','PG-13','R') NN | |
| director, cast_members | VARCHAR NULL | |
| synopsis | TEXT NULL | |
| poster_url, trailer_url | VARCHAR(500) NULL | |
| movie_status | ENUM('COMING_SOON','NOW_SHOWING','ARCHIVED') | default COMING_SOON |
| created_at | DATETIME | |

Index (movie_status, release_date).

### 4.6 `movie_genre`
PK (movie_id, genre_id). FK movie (ON DELETE CASCADE), FK genre.

### 4.7 `movie_review`
review_id PK; movie_id FK (CASCADE); user_id FK (CASCADE); rating TINYINT CK between 1 and 5; review_text;
created_at. UQ (movie_id, user_id) = one review per customer per movie.
Business rule (in the application): only customers with a CONFIRMED booking for that movie may review it.

### 4.8 `screen`
screen_id PK; cinema_id FK NN; screen_name; screen_type ENUM('STANDARD','3D','IMAX','VIP'); screen_status
ENUM('ACTIVE','MAINTENANCE','CLOSED'); rows_count, columns_count, total_seats. UQ (cinema_id, screen_name).
Seed: 6 screens (Gulberg: Screen 1, Screen 2 IMAX; DHA: Screen 1 3D, Screen 2 VIP; F-7: Screen 1, Screen 2 3D).

### 4.9 `seat_category`
seat_category_id PK; category_name UQ (Standard, Premium, VIP); price_multiplier DECIMAL(4,2) CK > 0.
Seed: Standard 1.00, Premium 1.25, VIP 1.60.

### 4.10 `seat`
seat_id PK; screen_id FK; seat_category_id FK; row_label VARCHAR(3) (A, B, C...); seat_number; seat_status
ENUM('ACTIVE','BROKEN'). UQ (screen_id, row_label, seat_number) = no duplicate position.
UQ (seat_id, screen_id) exists only to be the target of a composite foreign key (see section 6).

### 4.11 `showtime` (SHOW is a reserved word, so the table is called showtime)
| Column | Type | Notes |
|---|---|---|
| showtime_id | PK | |
| movie_id | FK -> movie | |
| screen_id | FK -> screen | |
| start_time, end_time | DATETIME NN | CK end_time > start_time |
| audio_language | VARCHAR(30) NN | |
| subtitle_language | VARCHAR(30) NULL | |
| base_price | DECIMAL(10,2) | CK >= 0 |
| show_status | ENUM('DRAFT','ON_SALE','SOLD_OUT','CANCELLED','COMPLETED') | default DRAFT |
| created_by | FK -> user_account NULL | who scheduled it |

UQ (screen_id, start_time); UQ (showtime_id, screen_id) (composite FK target); index (movie_id, start_time).
Trigger prevents overlapping shows on one screen.

### 4.12 `showtime_price`
PK (showtime_id, seat_category_id); price DECIMAL CK >= 0. FK showtime (CASCADE), FK seat_category.
Final price of each category for that show = `base_price x price_multiplier` (editable per show).

### 4.13 `promotion`
promotion_id PK; promo_code UQ; description; discount_type ENUM('PERCENT','FLAT'); discount_value CK > 0;
max_discount (cap for PERCENT, NULL = no cap); min_order_amount (default 0); valid_from, valid_to (CK to > from);
usage_limit_total (NULL = unlimited); is_active TINYINT(1).

### 4.14 `booking`
| Column | Type | Notes |
|---|---|---|
| booking_id | PK | |
| booking_reference | CHAR(10) UQ | shown to the customer, e.g. `CM7K2P9Q4X` |
| user_id | FK NULL | the customer; NULL for a walk-in guest |
| guest_phone | VARCHAR(30) NULL | for walk-ins |
| showtime_id | FK NN | |
| booking_channel | ENUM('WEB','COUNTER') | |
| sold_by_user_id | FK NULL | box-office staff for COUNTER sales |
| promotion_id | FK NULL | max one promo per booking |
| ticket_subtotal, food_subtotal, discount_amount, total_amount | DECIMAL(10,2) | all CK >= 0 |
| booking_status | ENUM('PENDING','CONFIRMED','CANCELLED','EXPIRED') | default PENDING |
| booking_time | DATETIME | |
| payment_deadline | DATETIME NULL | PENDING bookings expire after about 10 minutes |
| cancelled_at | DATETIME NULL | |

CK `ck_booking_who`: `user_id IS NOT NULL OR guest_phone IS NOT NULL`.
UQ (booking_id, showtime_id) = target of composite FK. Indexes (user_id, booking_time) and
(booking_status, payment_deadline).

### 4.15 `booking_seat` (junction booking <-> seat, one row per reserved seat)
| Column | Notes |
|---|---|
| booking_seat_id | PK |
| booking_id, showtime_id | composite FK -> booking (booking_id, showtime_id) |
| showtime_id, screen_id | composite FK -> showtime (showtime_id, screen_id) |
| seat_id, screen_id | composite FK -> seat (seat_id, screen_id) |
| seat_price | DECIMAL CK >= 0. PRICE SNAPSHOT at the time of holding |
| seat_status | ENUM('HELD','CONFIRMED','CANCELLED','EXPIRED') default HELD |
| hold_expires_at | DATETIME NULL |
| active_slot | GENERATED STORED: `CASE WHEN seat_status IN ('HELD','CONFIRMED') THEN 1 ELSE NULL END` |

UQ (showtime_id, seat_id, active_slot). This is the anti double-booking mechanism (section 6).

### 4.16 `ticket`
ticket_id PK; booking_seat_id UNIQUE NN (one ticket per reserved seat); ticket_code CHAR(16) UQ (encoded in the QR);
ticket_status ENUM('VALID','USED','CANCELLED'); issued_at; checked_in_at; checked_in_by_user_id FK -> user_account.

### 4.17 `payment` (payment attempts AND refunds)
payment_id PK; booking_id FK; payment_type ENUM('PAYMENT','REFUND'); amount CK > 0; payment_method
ENUM('CARD','EASYPAISA','JAZZCASH','CASH'); payment_status ENUM('PENDING','SUCCESS','FAILED');
transaction_reference VARCHAR(80) UQ; processed_by_user_id FK NULL; created_at; paid_at. Index (booking_id, payment_status).
Revenue = SUCCESS payments - SUCCESS refunds.

### 4.18 `food_item`
food_item_id PK; item_name UQ; category ENUM('SNACKS','MEALS','DRINKS','DESSERTS','COMBOS'); description;
emoji; current_price CK >= 0; availability_status ENUM('AVAILABLE','UNAVAILABLE').

### 4.19 `food_order`
food_order_id PK; booking_id FK; order_time; order_status ENUM('PLACED','PREPARING','READY','COLLECTED','CANCELLED');
total_amount CK >= 0.

### 4.20 `order_detail`
order_detail_id PK; food_order_id FK (CASCADE); food_item_id FK; quantity CK > 0; unit_price (SNAPSHOT of the price);
line_total = GENERATED STORED `quantity * unit_price`. UQ (food_order_id, food_item_id).

---------------------------------------------------------------------

## 5. Views, triggers and the stored procedure

### Views
| View | What it shows |
|---|---|
| `v_upcoming_shows` | future shows that are ON_SALE or SOLD_OUT: movie, cinema, city, screen, times, price |
| `v_showtime_occupancy` | per showtime: capacity (active seats of the screen) and seats_taken (HELD + CONFIRMED) |
| `v_booking_summary` | per booking: reference, customer name (or 'Walk-in guest'), movie, time, channel, status, total, confirmed seats |
| `v_revenue_by_cinema` | per cinema: number of bookings and net revenue (SUCCESS payments minus SUCCESS refunds) |

### Triggers
* `trg_showtime_no_overlap_ins` (BEFORE INSERT on showtime) and `trg_showtime_no_overlap_upd` (BEFORE UPDATE):
  raise `SIGNAL SQLSTATE '45000'` if another non-cancelled show on the same screen overlaps the new time range
  (`NEW.start_time < s.end_time AND NEW.end_time > s.start_time`). A UNIQUE key on (screen_id, start_time) alone cannot
  stop overlapping ranges, which is why a trigger is needed.

### Stored procedure
`sp_expire_unpaid_bookings()`: marks HELD seats of PENDING bookings whose `payment_deadline` has passed as EXPIRED, then
marks those bookings EXPIRED. (The application runs the same SQL itself when seats are requested.)

---------------------------------------------------------------------

## 6. Important design ideas (viva material)

1. **One user table with a role column** instead of separate customer and staff tables (same login, fewer joins).
   The CHECK `ck_user_branch` keeps customers out of branches.
2. **Junction tables** resolve many-to-many relations: `movie_genre`, `booking_seat`, `showtime_price`, `order_detail`.
3. **Preventing double booking** (the key problem of the project), two layers:
   * `booking_seat.active_slot` is a generated column that is `1` while a seat is HELD or CONFIRMED, and NULL once it is
     CANCELLED or EXPIRED. The UNIQUE key `(showtime_id, seat_id, active_slot)` therefore allows only one active row per
     seat per show, while old cancelled rows (NULL) are kept as history, because NULLs do not collide in a UNIQUE index.
   * The booking code locks the show row with `SELECT ... FOR UPDATE` inside a transaction, so two customers booking at the
     same moment are serialised.
4. **Composite foreign keys** make inconsistent data impossible. `booking_seat` references
   `booking (booking_id, showtime_id)`, `showtime (showtime_id, screen_id)` and `seat (seat_id, screen_id)`, so a seat
   always belongs to the same screen as the show, and a booking_seat always has the same show as its booking.
   That is why `seat`, `showtime` and `booking` each have an extra UNIQUE key containing their PK plus the other column.
5. **Price snapshots**: `booking_seat.seat_price` and `order_detail.unit_price` copy the price at purchase time. Changing a
   menu price or a show price later does not change old bookings (the price is not looked up again).
6. **Derived/generated columns**: `order_detail.line_total` and `booking_seat.active_slot` (both STORED).
   `booking.total_amount` is stored (denormalised) for speed and recomputed by the application on every change.
7. **Payments and refunds in one table** (`payment_type`): a refund is a negative event stored as a positive amount with
   type REFUND, so the ledger is complete: revenue = SUM(PAYMENT) - SUM(REFUND) over SUCCESS rows.
8. **Soft states instead of deleting**: bookings/seats become CANCELLED or EXPIRED, never deleted, so history and reports
   stay correct. Foreign keys without CASCADE block deleting anything that has history.
9. **ON DELETE rules**: CASCADE for pure child data (movie_genre, movie_review, showtime_price, order_detail);
   SET NULL for `audit_log.user_id` (keep the log when a user is removed); default RESTRICT everywhere else.
10. **Normalisation**: tables are in 3NF. Exceptions are intentional: the stored totals in `booking` and the price
    snapshots (documented denormalisation).
11. **Guest checkout**: `booking.user_id` is nullable and `guest_phone` holds the walk-in contact; the CHECK
    `ck_booking_who` guarantees one of them exists.

---------------------------------------------------------------------

## 7. Project flow

### 7.1 Customer online booking
1. Register / log in (`user_account`, role CUSTOMER).
2. Browse `movie` (status NOW_SHOWING / COMING_SOON), genres, reviews.
3. Choose a `showtime` (ON_SALE) in a cinema; the seat map is the `seat` rows of that show's screen. Seats already in
   `booking_seat` with status HELD/CONFIRMED for that show are shown as taken.
4. Select seats (max 8 per booking, max 3 open holds per customer):
   * INSERT `booking` (status PENDING, `payment_deadline` = now + 10 minutes),
   * INSERT one `booking_seat` per seat (status HELD, `seat_price` = the `showtime_price` of the seat's category).
5. Optional: food pre-order -> `food_order` + `order_detail` rows (price snapshot).
6. Optional: promo code -> `booking.promotion_id`, `discount_amount` calculated (section 8).
7. Pay (simulated gateway): INSERT `payment` (type PAYMENT, SUCCESS), `booking` -> CONFIRMED, `booking_seat` -> CONFIRMED,
   INSERT one `ticket` per seat (VALID, random `ticket_code`).
8. If the customer does not pay within 10 minutes: seats -> EXPIRED, booking -> EXPIRED (seats become free again).
9. Cancel: allowed until 2 hours before the show. `booking_seat` -> CANCELLED, `ticket` -> CANCELLED, a `payment` row of type
   REFUND (same method as the original payment) is inserted, booking -> CANCELLED.
10. After watching, the customer can write a `movie_review` (needs a CONFIRMED booking for that movie).

### 7.2 Box office (counter sale)
`POST /counter/sale`: in one transaction create the booking with `booking_channel = 'COUNTER'`, `sold_by_user_id`,
`user_id` NULL and `guest_phone`, seats CONFIRMED, optional food, a `payment` (often CASH), and the tickets.

### 7.3 Entry to the cinema (check-in)
Staff scan or type the `ticket_code`: `SELECT` the ticket, then `UPDATE ticket SET ticket_status = 'USED', checked_in_at = NOW(),
checked_in_by_user_id = ?` (only when the ticket is VALID and the show is today/valid).

### 7.4 Admin / manager
Maintain movies and genres, cinemas, screens and seat layouts (seat categories and multipliers), schedule showtimes
(the trigger rejects overlaps, `showtime_price` rows are created from `base_price x multiplier`), promotions, food menu,
update food order status (PLACED -> PREPARING -> READY -> COLLECTED), view dashboard and reports. Cancelling a showtime
cancels all its bookings and refunds them. Every write is stored in `audit_log`.

### 7.5 Status life-cycles
```text
booking      : PENDING -> CONFIRMED -> (CANCELLED)        PENDING -> EXPIRED / CANCELLED
booking_seat : HELD -> CONFIRMED -> CANCELLED             HELD -> EXPIRED / CANCELLED
ticket       : VALID -> USED                              VALID -> CANCELLED
payment      : PENDING -> SUCCESS / FAILED                (type PAYMENT or REFUND)
showtime     : DRAFT -> ON_SALE -> SOLD_OUT -> COMPLETED  (or CANCELLED)
food_order   : PLACED -> PREPARING -> READY -> COLLECTED  (or CANCELLED)
movie        : COMING_SOON -> NOW_SHOWING -> ARCHIVED
```

---------------------------------------------------------------------

## 8. Business formulas

* Show price per seat category: `showtime_price.price = showtime.base_price x seat_category.price_multiplier`.
* Seat price in a booking: copied from `showtime_price` into `booking_seat.seat_price`.
* `ticket_subtotal` = SUM(seat_price) of the booking's HELD/CONFIRMED seats.
* `food_subtotal` = SUM(total_amount) of its food orders that are not CANCELLED.
* Discount, on amount = ticket_subtotal + food_subtotal:
  * 0 if amount < `min_order_amount`;
  * PERCENT: `ROUND(amount x discount_value / 100)`, then capped by `max_discount` if set;
  * FLAT: `discount_value`, capped by `max_discount` if set;
  * never more than the amount.
* `total_amount = ticket_subtotal + food_subtotal - discount_amount` (never below 0).
* Promo usability: active, inside `valid_from..valid_to`, and `usage_limit_total` not reached (counting bookings that use it).
* Revenue = SUM(SUCCESS PAYMENT) - SUM(SUCCESS REFUND).
* Occupancy of a show = seats_taken / capacity (see `v_showtime_occupancy`).

---------------------------------------------------------------------

## 9. Query cookbook (evaluation practice)

All queries below are valid on this schema. Run them in phpMyAdmin or `mysql -u root cinemasystem`.
The data needs `php artisan db:seed` (showtimes, bookings, payments, food) to return rows.

### A. Basic SELECT / WHERE / ORDER BY / LIMIT

```sql
-- A1. All movies that are now showing, newest first
SELECT movie_id, title, duration_minutes, language, content_rating
FROM movie
WHERE movie_status = 'NOW_SHOWING'
ORDER BY release_date DESC;
```

```sql
-- A2. Movies longer than two hours that are not rated R
SELECT title, duration_minutes, content_rating
FROM movie
WHERE duration_minutes > 120 AND content_rating <> 'R';
```

```sql
-- A3. Active customers whose e-mail ends in .pk (pattern matching)
SELECT user_id, full_name, email
FROM user_account
WHERE role = 'CUSTOMER' AND account_status = 'ACTIVE' AND email LIKE '%.pk';
```

```sql
-- A4. Promotions valid right now, percent type only
SELECT promo_code, discount_value, max_discount, valid_to
FROM promotion
WHERE is_active = 1 AND NOW() BETWEEN valid_from AND valid_to AND discount_type = 'PERCENT';
```

```sql
-- A5. The 5 most expensive food items
SELECT item_name, category, current_price
FROM food_item
ORDER BY current_price DESC
LIMIT 5;
```

```sql
-- A6. Movies released in a date range, in Urdu or English
SELECT title, language, release_date
FROM movie
WHERE release_date BETWEEN '2026-11-01' AND '2026-12-31' AND language IN ('Urdu', 'English');
```

### B. Aggregates, GROUP BY, HAVING

```sql
-- B1. Number of movies per status
SELECT movie_status, COUNT(*) AS movies
FROM movie
GROUP BY movie_status;
```

```sql
-- B2. Seats per screen with their category split
SELECT sc.screen_name, sec.category_name, COUNT(*) AS seats
FROM seat s
JOIN screen sc ON sc.screen_id = s.screen_id
JOIN seat_category sec ON sec.seat_category_id = s.seat_category_id
GROUP BY sc.screen_id, sc.screen_name, sec.category_name
ORDER BY sc.screen_id, sec.category_name;
```

```sql
-- B3. Cinemas with more than one screen (HAVING)
SELECT c.cinema_name, COUNT(*) AS screens
FROM cinema c
JOIN screen s ON s.cinema_id = c.cinema_id
GROUP BY c.cinema_id, c.cinema_name
HAVING COUNT(*) > 1;
```

```sql
-- B4. Average rating and number of reviews per movie, best first
SELECT m.title, ROUND(AVG(r.rating), 2) AS avg_rating, COUNT(*) AS reviews
FROM movie m
JOIN movie_review r ON r.movie_id = m.movie_id
GROUP BY m.movie_id, m.title
ORDER BY avg_rating DESC, reviews DESC;
```

```sql
-- B5. Total revenue per payment method (successful payments minus successful refunds)
SELECT payment_method,
       SUM(CASE WHEN payment_type = 'PAYMENT' THEN amount ELSE -amount END) AS net_revenue
FROM payment
WHERE payment_status = 'SUCCESS'
GROUP BY payment_method;
```

```sql
-- B6. Bookings per day for the last 7 days (confirmed only)
SELECT DATE(booking_time) AS day, COUNT(*) AS bookings, SUM(total_amount) AS amount
FROM booking
WHERE booking_status = 'CONFIRMED' AND booking_time >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
GROUP BY DATE(booking_time)
ORDER BY day;
```

```sql
-- B7. Food units sold per category
SELECT fi.category, SUM(od.quantity) AS units, SUM(od.line_total) AS sales
FROM order_detail od
JOIN food_item fi ON fi.food_item_id = od.food_item_id
JOIN food_order fo ON fo.food_order_id = od.food_order_id
WHERE fo.order_status <> 'CANCELLED'
GROUP BY fi.category
ORDER BY sales DESC;
```

### C. JOINs (INNER, LEFT, multi-table)

```sql
-- C1. Movies with their genres in one line
SELECT m.title, GROUP_CONCAT(g.genre_name ORDER BY g.genre_name SEPARATOR ', ') AS genres
FROM movie m
JOIN movie_genre mg ON mg.movie_id = m.movie_id
JOIN genre g ON g.genre_id = mg.genre_id
GROUP BY m.movie_id, m.title;
```

```sql
-- C2. Timetable: movie, cinema, screen and time of every upcoming show
SELECT m.title, c.cinema_name, c.city, sc.screen_name, st.start_time, st.base_price
FROM showtime st
JOIN movie m ON m.movie_id = st.movie_id
JOIN screen sc ON sc.screen_id = st.screen_id
JOIN cinema c ON c.cinema_id = sc.cinema_id
WHERE st.start_time > NOW() AND st.show_status = 'ON_SALE'
ORDER BY st.start_time;
```

```sql
-- C3. LEFT JOIN: movies that have no showtime scheduled
SELECT m.movie_id, m.title
FROM movie m
LEFT JOIN showtime st ON st.movie_id = m.movie_id
WHERE st.showtime_id IS NULL;
```

```sql
-- C4. Booking details: customer, movie, seats and tickets of one booking reference
SELECT b.booking_reference, u.full_name, m.title, st.start_time,
       CONCAT(s.row_label, s.seat_number) AS seat, bs.seat_price, t.ticket_code, t.ticket_status
FROM booking b
JOIN user_account u ON u.user_id = b.user_id
JOIN showtime st ON st.showtime_id = b.showtime_id
JOIN movie m ON m.movie_id = st.movie_id
JOIN booking_seat bs ON bs.booking_id = b.booking_id
JOIN seat s ON s.seat_id = bs.seat_id
LEFT JOIN ticket t ON t.booking_seat_id = bs.booking_seat_id
WHERE b.booking_reference = 'CM7K2P9Q4X';
```

```sql
-- C5. Walk-in (counter) sales with the cashier who sold them
SELECT b.booking_reference, b.guest_phone, staff.full_name AS sold_by, b.total_amount
FROM booking b
JOIN user_account staff ON staff.user_id = b.sold_by_user_id
WHERE b.booking_channel = 'COUNTER';
```

```sql
-- C6. Customers who never made a booking (LEFT JOIN + IS NULL)
SELECT u.user_id, u.full_name, u.email
FROM user_account u
LEFT JOIN booking b ON b.user_id = u.user_id
WHERE u.role = 'CUSTOMER' AND b.booking_id IS NULL;
```

```sql
-- C7. Food ordered with each booking
SELECT b.booking_reference, fi.item_name, od.quantity, od.unit_price, od.line_total
FROM booking b
JOIN food_order fo ON fo.booking_id = b.booking_id
JOIN order_detail od ON od.food_order_id = fo.food_order_id
JOIN food_item fi ON fi.food_item_id = od.food_item_id
ORDER BY b.booking_id;
```

```sql
-- C8. Self-join style: staff members and the branch they work in
SELECT u.full_name, u.role, c.cinema_name
FROM user_account u
JOIN cinema c ON c.cinema_id = u.cinema_id
WHERE u.role <> 'CUSTOMER';
```

### D. Sub-queries

```sql
-- D1. Movies with an average rating above the overall average rating
SELECT m.title, ROUND(AVG(r.rating), 2) AS avg_rating
FROM movie m
JOIN movie_review r ON r.movie_id = m.movie_id
GROUP BY m.movie_id, m.title
HAVING AVG(r.rating) > (SELECT AVG(rating) FROM movie_review);
```

```sql
-- D2. Customers who spent more than the average confirmed booking total
SELECT u.full_name, SUM(b.total_amount) AS spent
FROM user_account u
JOIN booking b ON b.user_id = u.user_id
WHERE b.booking_status = 'CONFIRMED'
GROUP BY u.user_id, u.full_name
HAVING SUM(b.total_amount) > (SELECT AVG(total_amount) FROM booking WHERE booking_status = 'CONFIRMED');
```

```sql
-- D3. Shows that still have free seats (correlated sub-query with the occupancy view logic)
SELECT st.showtime_id, m.title, st.start_time
FROM showtime st
JOIN movie m ON m.movie_id = st.movie_id
WHERE (SELECT COUNT(*) FROM seat s WHERE s.screen_id = st.screen_id AND s.seat_status = 'ACTIVE')
    > (SELECT COUNT(*) FROM booking_seat bs
        WHERE bs.showtime_id = st.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED'));
```

```sql
-- D4. Movies that have been booked at least once (EXISTS)
SELECT m.title
FROM movie m
WHERE EXISTS (SELECT 1 FROM showtime st
              JOIN booking b ON b.showtime_id = st.showtime_id AND b.booking_status = 'CONFIRMED'
              WHERE st.movie_id = m.movie_id);
```

```sql
-- D5. Movies that were never booked (NOT EXISTS)
SELECT m.title
FROM movie m
WHERE NOT EXISTS (SELECT 1 FROM showtime st
                  JOIN booking b ON b.showtime_id = st.showtime_id
                  WHERE st.movie_id = m.movie_id);
```

```sql
-- D6. The most expensive food item in each category (correlated sub-query)
SELECT f.category, f.item_name, f.current_price
FROM food_item f
WHERE f.current_price = (SELECT MAX(f2.current_price) FROM food_item f2 WHERE f2.category = f.category);
```

```sql
-- D7. The movie with the most confirmed tickets (sub-query in FROM)
SELECT x.title, x.tickets
FROM (SELECT m.title, COUNT(*) AS tickets
        FROM booking_seat bs
        JOIN booking b ON b.booking_id = bs.booking_id
        JOIN showtime st ON st.showtime_id = bs.showtime_id
        JOIN movie m ON m.movie_id = st.movie_id
       WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED'
       GROUP BY m.movie_id, m.title) x
ORDER BY x.tickets DESC
LIMIT 1;
```

### E. Business questions (reports)

```sql
-- E1. Free seats of a show (seats that are not held or confirmed), seat map for showtime 1
SELECT s.seat_id, s.row_label, s.seat_number
FROM showtime st
JOIN seat s ON s.screen_id = st.screen_id AND s.seat_status = 'ACTIVE'
LEFT JOIN booking_seat bs ON bs.seat_id = s.seat_id AND bs.showtime_id = st.showtime_id
                         AND bs.seat_status IN ('HELD', 'CONFIRMED')
WHERE st.showtime_id = 1 AND bs.booking_seat_id IS NULL
ORDER BY s.row_label, s.seat_number;
```

```sql
-- E2. Occupancy percentage of every show (using the view)
SELECT m.title, st.start_time, o.capacity, o.seats_taken,
       ROUND(100 * o.seats_taken / o.capacity, 1) AS occupancy_percent
FROM v_showtime_occupancy o
JOIN showtime st ON st.showtime_id = o.showtime_id
JOIN movie m ON m.movie_id = st.movie_id
ORDER BY occupancy_percent DESC;
```

```sql
-- E3. Net revenue per cinema (using the view)
SELECT cinema_name, bookings, net_revenue
FROM v_revenue_by_cinema
ORDER BY net_revenue DESC;
```

```sql
-- E4. Top 5 customers by money spent
SELECT u.full_name, COUNT(*) AS bookings, SUM(b.total_amount) AS spent
FROM booking b
JOIN user_account u ON u.user_id = b.user_id
WHERE b.booking_status = 'CONFIRMED'
GROUP BY u.user_id, u.full_name
ORDER BY spent DESC
LIMIT 5;
```

```sql
-- E5. How many times each promo code was used and the total discount given
SELECT p.promo_code, COUNT(b.booking_id) AS times_used, COALESCE(SUM(b.discount_amount), 0) AS discount_given
FROM promotion p
LEFT JOIN booking b ON b.promotion_id = p.promotion_id AND b.booking_status = 'CONFIRMED'
GROUP BY p.promotion_id, p.promo_code
ORDER BY times_used DESC;
```

```sql
-- E6. Bookings that expired without payment, and how many seats that released
SELECT b.booking_reference, b.booking_time, b.payment_deadline, COUNT(bs.booking_seat_id) AS seats_released
FROM booking b
JOIN booking_seat bs ON bs.booking_id = b.booking_id
WHERE b.booking_status = 'EXPIRED'
GROUP BY b.booking_id, b.booking_reference, b.booking_time, b.payment_deadline;
```

```sql
-- E7. Refunds issued, with the booking and the method
SELECT b.booking_reference, p.amount AS refunded, p.payment_method, p.paid_at
FROM payment p
JOIN booking b ON b.booking_id = p.booking_id
WHERE p.payment_type = 'REFUND' AND p.payment_status = 'SUCCESS'
ORDER BY p.paid_at DESC;
```

```sql
-- E8. Tickets that were checked in, with the staff member who scanned them
SELECT t.ticket_code, t.checked_in_at, u.full_name AS checked_in_by
FROM ticket t
JOIN user_account u ON u.user_id = t.checked_in_by_user_id
WHERE t.ticket_status = 'USED'
ORDER BY t.checked_in_at DESC;
```

```sql
-- E9. Seat-category revenue: how much each category earned
SELECT sec.category_name, COUNT(*) AS seats_sold, SUM(bs.seat_price) AS revenue
FROM booking_seat bs
JOIN seat s ON s.seat_id = bs.seat_id
JOIN seat_category sec ON sec.seat_category_id = s.seat_category_id
WHERE bs.seat_status = 'CONFIRMED'
GROUP BY sec.seat_category_id, sec.category_name;
```

```sql
-- E10. Busiest start hours of the day
SELECT HOUR(st.start_time) AS hour_of_day, COUNT(*) AS tickets
FROM booking_seat bs
JOIN showtime st ON st.showtime_id = bs.showtime_id
WHERE bs.seat_status = 'CONFIRMED'
GROUP BY HOUR(st.start_time)
ORDER BY tickets DESC;
```

### F. Window functions and CTEs (MySQL 8 / MariaDB 10.2+)

```sql
-- F1. Rank movies by tickets sold
SELECT title, tickets, RANK() OVER (ORDER BY tickets DESC) AS rank_no
FROM (SELECT m.title, COUNT(*) AS tickets
        FROM booking_seat bs
        JOIN showtime st ON st.showtime_id = bs.showtime_id
        JOIN movie m ON m.movie_id = st.movie_id
       WHERE bs.seat_status = 'CONFIRMED'
       GROUP BY m.movie_id, m.title) t;
```

```sql
-- F2. Running total of daily revenue
SELECT day, revenue, SUM(revenue) OVER (ORDER BY day) AS running_total
FROM (SELECT DATE(paid_at) AS day,
             SUM(CASE WHEN payment_type = 'PAYMENT' THEN amount ELSE -amount END) AS revenue
        FROM payment
       WHERE payment_status = 'SUCCESS'
       GROUP BY DATE(paid_at)) d;
```

```sql
-- F3. CTE: cinemas ranked by net revenue
WITH rev AS (
  SELECT c.cinema_name,
         SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS net
    FROM payment p
    JOIN booking b ON b.booking_id = p.booking_id
    JOIN showtime st ON st.showtime_id = b.showtime_id
    JOIN screen sc ON sc.screen_id = st.screen_id
    JOIN cinema c ON c.cinema_id = sc.cinema_id
   WHERE p.payment_status = 'SUCCESS'
   GROUP BY c.cinema_id, c.cinema_name)
SELECT cinema_name, net, DENSE_RANK() OVER (ORDER BY net DESC) AS position
FROM rev;
```

### G. INSERT / UPDATE / DELETE (the DML the application performs)

```sql
-- G1. Add a movie and attach genres (two inserts)
INSERT INTO movie (title, duration_minutes, release_date, language, content_rating, movie_status)
VALUES ('Sample Movie', 120, '2026-12-25', 'English', 'PG-13', 'COMING_SOON');
INSERT INTO movie_genre (movie_id, genre_id) VALUES (LAST_INSERT_ID(), 1), (LAST_INSERT_ID(), 5);
```

```sql
-- G2. Hold two seats for a customer (booking + booking_seat), the 10-minute hold
INSERT INTO booking (booking_reference, user_id, showtime_id, booking_channel, booking_status, payment_deadline)
VALUES ('CMEXAMPLE1', 1, 1, 'WEB', 'PENDING', DATE_ADD(NOW(), INTERVAL 10 MINUTE));
INSERT INTO booking_seat (booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status, hold_expires_at)
VALUES (LAST_INSERT_ID(), 1, 1, 1, 1000.00, 'HELD', DATE_ADD(NOW(), INTERVAL 10 MINUTE));
```

```sql
-- G3. Confirm a booking after payment
UPDATE booking SET booking_status = 'CONFIRMED' WHERE booking_id = 1 AND booking_status = 'PENDING';
UPDATE booking_seat SET seat_status = 'CONFIRMED', hold_expires_at = NULL WHERE booking_id = 1 AND seat_status = 'HELD';
```

```sql
-- G4. Cancel a booking and release its seats
UPDATE booking_seat SET seat_status = 'CANCELLED' WHERE booking_id = 1;
UPDATE booking SET booking_status = 'CANCELLED', cancelled_at = NOW() WHERE booking_id = 1;
```

```sql
-- G5. Expire unpaid bookings (what sp_expire_unpaid_bookings does)
UPDATE booking_seat bs
JOIN booking b ON b.booking_id = bs.booking_id
SET bs.seat_status = 'EXPIRED'
WHERE b.booking_status = 'PENDING' AND b.payment_deadline < NOW() AND bs.seat_status = 'HELD';
UPDATE booking SET booking_status = 'EXPIRED' WHERE booking_status = 'PENDING' AND payment_deadline < NOW();
```

```sql
-- G6. Raise every food price in the DRINKS category by 10 percent
UPDATE food_item SET current_price = ROUND(current_price * 1.10, 2) WHERE category = 'DRINKS';
```

```sql
-- G7. Remove a review (only the row, no cascade needed)
DELETE FROM movie_review WHERE review_id = 1;
```

```sql
-- G8. Check-in a ticket
UPDATE ticket
SET ticket_status = 'USED', checked_in_at = NOW(), checked_in_by_user_id = 8
WHERE ticket_code = 'ABCDEF1234567890' AND ticket_status = 'VALID';
```

### H. Transaction and locking (how double booking is avoided)

```sql
START TRANSACTION;
-- lock the show row so concurrent buyers wait for each other
SELECT showtime_id, screen_id, show_status FROM showtime WHERE showtime_id = 1 FOR UPDATE;
-- check which of the wanted seats are still free
SELECT seat_id FROM booking_seat
WHERE showtime_id = 1 AND seat_id IN (1, 2, 3) AND seat_status IN ('HELD', 'CONFIRMED');
-- if none returned, insert booking + booking_seat rows (see G2); the UNIQUE key is the last safety net
COMMIT;
```

### I. DDL (schema) examples to know

```sql
-- I1. A view
CREATE OR REPLACE VIEW v_now_showing AS
SELECT movie_id, title, language, duration_minutes FROM movie WHERE movie_status = 'NOW_SHOWING';
```

```sql
-- I2. Add a column (this is how the food emoji column was added)
ALTER TABLE food_item ADD COLUMN emoji VARCHAR(16) NULL AFTER description;
```

```sql
-- I3. Add an index for a frequent search
CREATE INDEX ix_booking_showtime ON booking (showtime_id, booking_status);
```

---------------------------------------------------------------------

## 10. Likely viva questions with short answers

1. **How do you stop two people booking the same seat?** Generated column `active_slot` + UNIQUE
   `(showtime_id, seat_id, active_slot)`, plus a transaction with `SELECT ... FOR UPDATE` on the showtime row.
2. **Why store `seat_price` in `booking_seat`?** Price snapshot: later price changes must not alter old bookings.
3. **Why a separate `ticket` table?** One QR/ticket code per seat; each can be checked in separately.
4. **Why are refunds in the `payment` table?** One ledger: revenue = SUM(PAYMENT) - SUM(REFUND) on SUCCESS rows.
5. **Why composite foreign keys?** They guarantee the seat belongs to the show's screen and the seat row belongs to the same show as its booking.
6. **What is a junction table?** A table that turns a many-to-many relation into two one-to-many relations
   (`movie_genre`, `booking_seat`, `order_detail`, `showtime_price`).
7. **Why a trigger on showtime?** A UNIQUE key cannot detect overlapping time ranges on one screen.
8. **Why can `booking.user_id` be NULL?** Walk-in counter customers have no account; `guest_phone` identifies them.
9. **What is `ON DELETE CASCADE` used for here?** Child rows that make no sense without the parent (genres of a movie,
   reviews, prices of a show, lines of a food order). Elsewhere deletion is blocked to protect history.
10. **How are passwords stored?** Bcrypt hash in `password_hash`; reset tokens are stored only as SHA-256 hash.
11. **Is the schema normalised?** Yes, 3NF, with documented denormalisation (stored totals, price snapshots).
12. **What does the audit log give you?** Accountability: who changed which row, old and new value, from which IP.
13. **Why DECIMAL and not FLOAT for money?** Exact arithmetic, no rounding errors.
14. **Why ENUM for statuses?** Restricts values at the database level and documents the allowed life-cycle.
15. **What is a view used for here?** Ready-made report queries (`v_revenue_by_cinema`, `v_showtime_occupancy`, ...).

---------------------------------------------------------------------

## 11. How to run the database

```text
1. Start MySQL in XAMPP
2. mysql -u root < database/schema.sql        creates database "cinemasystem" with all tables, views, triggers, reference data
3. cd backend && php artisan db:seed           cinemas, users, movies, screens/seats, showtimes, promotions, food, sample sales
4. All SQL used by the application: database/queries.sql  (numbered per module: [1.01] ... [9.17], seeders [S.01]...)
```

## 12. Prompt you can give ChatGPT together with this file

> Here is the full documentation of my cinema database project. Act as my database examiner. First ask me 20 questions
> about the schema and design (keys, constraints, normalisation, triggers, views). Then give me 30 query-writing tasks
> in increasing difficulty (SELECT, JOIN, GROUP BY, sub-queries, window functions, DML, transactions), one at a time,
> check my answer against this schema, and explain mistakes. Use only the tables and columns described here.
