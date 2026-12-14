/* ==========================================================================================================
   QISSA - CINEMA MANAGEMENT AND ONLINE TICKET BOOKING SYSTEM
   ALL SQL QUERIES OF THE SOFTWARE, MODULE BY MODULE

   The software has no ORM and no models: every query is written out as SQL inside the Laravel controllers
   (backend/app/Http/Controllers/*.php) with DB::select / insert / update / delete. This file collects all of them.

   How to read it
     - "?" is a bound parameter (prepared statement); the comment after it says what is passed in.
     - "[1.05]" numbers a query: module 1, query 5. The comment names the API call that runs it
       (for example "POST /api/auth/register") and what it is for.
     - Queries marked "[AND sc.cinema_id = ?]" get that extra condition for MANAGER and BOX_OFFICE staff, who may only
       see their own cinema. An ADMIN sees every cinema.
     - Foreign-key refusals (SQLSTATE 23000) are not errors of the program: they are the database protecting its history,
       and the controller turns them into a friendly message ("cannot be deleted, archive it instead").
     - Transactions: BEGIN ... COMMIT is used wherever several statements must succeed together
       (creating a movie with its genres, a screen with its seats, a show with its prices, holding seats, paying,
       cancelling a show with all its refunds, a box-office sale).
     - The table structure (CREATE TABLE, keys, constraints, indexes) is NOT repeated here: see database/schema.sql
       and the diagram database/erd.html. The 20 tables are: cinema, user_account, audit_log, genre, movie, movie_genre,
       movie_review, screen, seat_category, seat, showtime, showtime_price, promotion, booking, booking_seat, ticket,
       payment, food_item, food_order, order_detail.

   Contents
     Module 1  Users and security          Auth, users, audit log                       queries 1.01 - 1.23
     Module 2  Movie catalogue             movies, genres, reviews                      queries 2.01 - 2.22
     Module 3  Cinemas, screens, seats     cinemas, screens, seat layout, categories    queries 3.01 - 3.19
     Module 4  Showtimes and prices        timetable, scheduling, cancelling a show     queries 4.01 - 4.26
     Module 5  Promotions                  promo codes                                  queries 5.01 - 5.07
     Module 6  Bookings, tickets           holds, food, promo, payment, cancel, counter sale, check-in   queries 6.01 - 6.59
     Module 7  Payments ledger             payments, refunds, totals                    queries 7.01 - 7.03
     Module 8  Food menu and orders        menu, kitchen board                          queries 8.01 - 8.09
     Module 9  Dashboard and reports       aggregate reports                            queries 9.01 - 9.17
     Seeders   demo data                   S.01 - S.26
   ========================================================================================================== */

/* ==========================================================================================================
   MODULE 1 - USERS & SECURITY
   Tables: user_account, audit_log, cinema
   Controllers: AuthController, UserController, AuditLogController, middleware AuthenticateToken,
                trait LogsAudit (used by every module that writes to audit_log)
   ========================================================================================================== */

/* ---------------------------------------------------------------- AuthController */

-- [1.01] POST /api/auth/login - find the account by e-mail (the column is UNIQUE)
SELECT user_id, password_hash, account_status
  FROM user_account
 WHERE email = ?;                                   -- ? = e-mail typed by the user

-- [1.02] POST /api/auth/login - remember when the user last signed in
UPDATE user_account SET last_login_at = NOW() WHERE user_id = ?;

-- [1.03] profile returned to the front end (login, register, me, profile, password change)
--        never selects password_hash or the reset token
SELECT user_id, role, cinema_id, full_name, email, phone, account_status, created_at, last_login_at
  FROM user_account
 WHERE user_id = ?;

-- [1.04] POST /api/auth/register - is the e-mail already used?
SELECT user_id FROM user_account WHERE email = ?;

-- [1.05] POST /api/auth/register - public sign-up always creates a CUSTOMER without a branch
--        (a duplicate e-mail raised by the UNIQUE key, SQLSTATE 23000, is reported as "email already exists")
INSERT INTO user_account (role, cinema_id, full_name, email, phone, password_hash, account_status, last_login_at)
VALUES ('CUSTOMER', NULL, ?, ?, ?, ?, 'ACTIVE', NOW());   -- ? = name, e-mail, phone, bcrypt hash

-- [1.06] PUT /api/auth/profile - change own name and phone
UPDATE user_account SET full_name = ?, phone = ? WHERE user_id = ?;

-- [1.07] PUT /api/auth/password - read the current hash to verify the old password
SELECT password_hash FROM user_account WHERE user_id = ?;

-- [1.08] PUT /api/auth/password - store the new bcrypt hash (the old token stops working: it carries a hash fingerprint)
UPDATE user_account SET password_hash = ? WHERE user_id = ?;

-- [1.09] POST /api/auth/forgot-password - only an ACTIVE account can ask for a reset link
SELECT user_id, full_name, email
  FROM user_account
 WHERE email = ? AND account_status = 'ACTIVE';

-- [1.10] POST /api/auth/forgot-password - store SHA-256 of the one-time token, valid for 60 minutes
UPDATE user_account
   SET reset_token_hash = ?, reset_token_expires_at = DATE_ADD(NOW(), INTERVAL 60 MINUTE)
 WHERE user_id = ?;

-- [1.11] POST /api/auth/reset-password - find an account with a live (not expired) token
SELECT user_id, reset_token_hash
  FROM user_account
 WHERE email = ?
   AND reset_token_hash IS NOT NULL
   AND reset_token_expires_at > NOW();

-- [1.12] POST /api/auth/reset-password - new password in, token out (a link works only once)
UPDATE user_account
   SET password_hash = ?, reset_token_hash = NULL, reset_token_expires_at = NULL
 WHERE user_id = ?;

/* ---------------------------------------------------------------- AuthenticateToken (every protected request) */

-- [1.13] load the signed-in user on every request, so suspending an account or changing its password has effect at once
SELECT user_id, role, cinema_id, full_name, email, phone, password_hash,
       account_status, created_at, last_login_at
  FROM user_account
 WHERE user_id = ?;

/* ---------------------------------------------------------------- LogsAudit trait (all modules) */

-- [1.14] one audit row per important action: who, what, which row, old and new values (JSON text), from which IP
INSERT INTO audit_log (user_id, action, entity_name, entity_id, old_value, new_value, ip_address)
VALUES (?, ?, ?, ?, ?, ?, ?);

/* ---------------------------------------------------------------- UserController (ADMIN only) */

-- [1.15] GET /api/users - all users with the name of their branch
SELECT u.user_id, u.role, u.cinema_id, c.cinema_name, u.full_name, u.email, u.phone,
       u.account_status, u.created_at, u.last_login_at
  FROM user_account u
  LEFT JOIN cinema c ON c.cinema_id = u.cinema_id
 ORDER BY u.created_at DESC, u.user_id DESC;

-- [1.16] one user (used after create/update and before update/delete/reset)
SELECT u.user_id, u.role, u.cinema_id, c.cinema_name, u.full_name, u.email, u.phone,
       u.account_status, u.created_at, u.last_login_at
  FROM user_account u
  LEFT JOIN cinema c ON c.cinema_id = u.cinema_id
 WHERE u.user_id = ?;

-- [1.17] create / update: the e-mail must be unique (ignoring the user being edited; 0 when creating)
SELECT user_id FROM user_account WHERE email = ? AND user_id <> ?;

-- [1.18] create / update: MANAGER and BOX_OFFICE must belong to an existing cinema
SELECT cinema_id FROM cinema WHERE cinema_id = ?;

-- [1.19] POST /api/users - create a user of any role
INSERT INTO user_account (role, cinema_id, full_name, email, phone, password_hash, account_status)
VALUES (?, ?, ?, ?, ?, ?, ?);

-- [1.20] PUT /api/users/{id} - change name, e-mail, phone, role, branch, status
UPDATE user_account
   SET full_name = ?, email = ?, phone = ?, role = ?, cinema_id = ?, account_status = ?
 WHERE user_id = ?;

-- [1.21] DELETE /api/users/{id} - foreign keys (booking, showtime, review ...) refuse the delete when history exists
DELETE FROM user_account WHERE user_id = ?;

-- [1.22] POST /api/users/{id}/reset-password - temporary password, any pending reset link is cancelled
UPDATE user_account
   SET password_hash = ?, reset_token_hash = NULL, reset_token_expires_at = NULL
 WHERE user_id = ?;

/* ---------------------------------------------------------------- AuditLogController (ADMIN only) */

-- [1.23] GET /api/audit-logs - the latest 1000 audit rows with the name of the user
SELECT a.audit_id, a.user_id, u.full_name AS user_name, a.action, a.entity_name, a.entity_id,
       a.old_value, a.new_value, a.ip_address, a.created_at
  FROM audit_log a
  LEFT JOIN user_account u ON u.user_id = a.user_id
 ORDER BY a.created_at DESC, a.audit_id DESC
 LIMIT 1000;


/* ==========================================================================================================
   MODULE 2 - MOVIE CATALOGUE
   Tables: genre, movie, movie_genre, movie_review (+ user_account for the reviewer, booking/showtime for the review rule)
   Controller: MovieController
   ========================================================================================================== */

-- [2.01] GET /api/catalogue (public) - all genres
SELECT genre_id, genre_name FROM genre ORDER BY genre_name;

-- [2.02] GET /api/catalogue - all movies, newest release first
SELECT movie_id, title, duration_minutes, release_date, language, content_rating, director,
       cast_members, synopsis, poster_url, trailer_url, movie_status, created_at
  FROM movie
 ORDER BY release_date DESC, movie_id DESC;

-- [2.03] GET /api/catalogue - which genres each movie has (many-to-many link table)
SELECT movie_id, genre_id FROM movie_genre ORDER BY movie_id, genre_id;

-- [2.04] GET /api/catalogue - all reviews with the reviewer's name
SELECT r.review_id, r.movie_id, r.user_id, u.full_name AS reviewer_name,
       r.rating, r.review_text, r.created_at
  FROM movie_review r
  JOIN user_account u ON u.user_id = r.user_id
 ORDER BY r.created_at DESC, r.review_id DESC;

-- [2.05] one movie (used after create/update and before update/delete)
SELECT movie_id, title, duration_minutes, release_date, language, content_rating, director,
       cast_members, synopsis, poster_url, trailer_url, movie_status, created_at
  FROM movie WHERE movie_id = ?;

-- [2.06] genre ids of one movie
SELECT genre_id FROM movie_genre WHERE movie_id = ? ORDER BY genre_id;

-- [2.07] check that every chosen genre exists (the number of ? equals the number of chosen genres)
SELECT COUNT(*) AS n FROM genre WHERE genre_id IN (?, ?, ?);

-- [2.08] POST /api/movies - runs inside one transaction together with 2.12
INSERT INTO movie (title, duration_minutes, release_date, language, content_rating, director,
                   cast_members, synopsis, poster_url, trailer_url, movie_status)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?);

-- [2.09] PUT /api/movies/{id} - runs inside one transaction together with 2.11 and 2.12
UPDATE movie
   SET title = ?, duration_minutes = ?, release_date = ?, language = ?, content_rating = ?, director = ?,
       cast_members = ?, synopsis = ?, poster_url = ?, trailer_url = ?, movie_status = ?
 WHERE movie_id = ?;

-- [2.10] DELETE /api/movies/{id} - movie_genre and movie_review rows go with it (ON DELETE CASCADE);
--        a movie that has showtimes is refused by the foreign key (SQLSTATE 23000 -> "archive it instead")
DELETE FROM movie WHERE movie_id = ?;

-- [2.11] replace the genres of a movie: first remove the old links ...
DELETE FROM movie_genre WHERE movie_id = ?;

-- [2.12] ... then insert one row per chosen genre
INSERT INTO movie_genre (movie_id, genre_id) VALUES (?, ?);

-- [2.13] POST /api/genres - case-insensitive duplicate check
SELECT genre_id FROM genre WHERE LOWER(genre_name) = LOWER(?);

-- [2.14] POST /api/genres
INSERT INTO genre (genre_name) VALUES (?);

-- [2.15] DELETE /api/genres/{id} - read the genre first (for the 404 and the audit trail)
SELECT genre_id, genre_name FROM genre WHERE genre_id = ?;

-- [2.16] DELETE /api/genres/{id} - refused by the foreign key while a movie still uses the genre
DELETE FROM genre WHERE genre_id = ?;

-- [2.17] POST /api/movies/{id}/reviews - one review per customer per movie (also the unique key uq_review_once)
SELECT review_id FROM movie_review WHERE movie_id = ? AND user_id = ?;

-- [2.18] POST /api/movies/{id}/reviews - only a customer with a CONFIRMED booking for this movie may review it
SELECT b.booking_id
  FROM booking b
  JOIN showtime s ON s.showtime_id = b.showtime_id
 WHERE b.user_id = ? AND b.booking_status = 'CONFIRMED' AND s.movie_id = ?
 LIMIT 1;

-- [2.19] POST /api/movies/{id}/reviews
INSERT INTO movie_review (movie_id, user_id, rating, review_text) VALUES (?, ?, ?, ?);

-- [2.20] the review that was just written, with the reviewer's name
SELECT r.review_id, r.movie_id, r.user_id, u.full_name AS reviewer_name, r.rating, r.review_text, r.created_at
  FROM movie_review r JOIN user_account u ON u.user_id = r.user_id
 WHERE r.review_id = ?;

-- [2.21] DELETE /api/reviews/{id} - read the review first (for the audit trail)
SELECT review_id, movie_id, user_id, rating, review_text FROM movie_review WHERE review_id = ?;

-- [2.22] DELETE /api/reviews/{id}
DELETE FROM movie_review WHERE review_id = ?;


/* ==========================================================================================================
   MODULE 3 - CINEMAS, SCREENS AND SEATS
   Tables: cinema, screen, seat_category, seat
   Controller: VenueController
   ========================================================================================================== */

/* ---------------------------------------------------------------- GET /api/venues (public) */

-- [3.01] all cinemas
SELECT cinema_id, cinema_name, city, address, contact_number, cinema_status
  FROM cinema ORDER BY city, cinema_name;

-- [3.02] all screens
SELECT screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats
  FROM screen ORDER BY cinema_id, screen_id;

-- [3.03] seat categories (Standard / Premium / VIP) with their price multiplier
SELECT seat_category_id, category_name, price_multiplier FROM seat_category ORDER BY seat_category_id;

-- [3.04] every seat of every screen
SELECT seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status
  FROM seat ORDER BY seat_id;

/* ---------------------------------------------------------------- cinemas (ADMIN) */

-- [3.05] one cinema
SELECT cinema_id, cinema_name, city, address, contact_number, cinema_status FROM cinema WHERE cinema_id = ?;

-- [3.06] a cinema name must be unique inside a city (0 when creating)
SELECT cinema_id FROM cinema
 WHERE LOWER(city) = LOWER(?) AND LOWER(cinema_name) = LOWER(?) AND cinema_id <> ?;

-- [3.07] POST /api/cinemas
INSERT INTO cinema (cinema_name, city, address, contact_number, cinema_status) VALUES (?, ?, ?, ?, ?);

-- [3.08] PUT /api/cinemas/{id}
UPDATE cinema SET cinema_name = ?, city = ?, address = ?, contact_number = ?, cinema_status = ? WHERE cinema_id = ?;

-- [3.09] DELETE /api/cinemas/{id} - refused by the foreign keys while screens or staff belong to the cinema
DELETE FROM cinema WHERE cinema_id = ?;

/* ---------------------------------------------------------------- screens (ADMIN) */

-- [3.10] one screen
SELECT screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats
  FROM screen WHERE screen_id = ?;

-- [3.11] a screen name must be unique inside its cinema (0 when creating)
SELECT screen_id FROM screen WHERE cinema_id = ? AND LOWER(screen_name) = LOWER(?) AND screen_id <> ?;

-- [3.12] POST /api/screens - the screen and all its seats are created in ONE transaction
INSERT INTO screen (cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats)
VALUES (?, ?, ?, 'ACTIVE', ?, ?, ?);                 -- total_seats = rows * columns

-- [3.13] ... one INSERT per seat: rows A, B, C ... and seat numbers 1..columns; the category depends on the row
--        (back rows are Premium / VIP, a VIP screen has no Standard seats)
INSERT INTO seat (screen_id, seat_category_id, row_label, seat_number, seat_status)
VALUES (?, ?, ?, ?, 'ACTIVE');

-- [3.14] PUT /api/screens/{id} - rename, change type or status (ACTIVE / MAINTENANCE / CLOSED)
UPDATE screen SET screen_name = ?, screen_type = ?, screen_status = ? WHERE screen_id = ?;

-- [3.15] DELETE /api/screens/{id} - one transaction: seats first, then the screen
--        (the foreign keys refuse it while showtimes or booked seats point here -> the transaction is rolled back)
DELETE FROM seat WHERE screen_id = ?;
DELETE FROM screen WHERE screen_id = ?;

/* ---------------------------------------------------------------- seat layout (ADMIN) */

-- [3.16] PUT /api/screens/{id}/seats - valid categories and the seats that belong to this screen
SELECT seat_category_id FROM seat_category;
SELECT seat_id FROM seat WHERE screen_id = ?;

-- [3.17] change the category or mark a seat BROKEN (one UPDATE per changed seat, all in one transaction)
UPDATE seat SET seat_category_id = ?, seat_status = ? WHERE seat_id = ? AND screen_id = ?;

-- [3.18] the saved layout returned to the browser
SELECT seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status
  FROM seat WHERE screen_id = ? ORDER BY seat_id;

/* ---------------------------------------------------------------- seat categories (ADMIN) */

-- [3.19] PUT /api/seat-categories/{id} - read, then change the price multiplier
SELECT seat_category_id, category_name, price_multiplier FROM seat_category WHERE seat_category_id = ?;
UPDATE seat_category SET price_multiplier = ? WHERE seat_category_id = ?;


/* ==========================================================================================================
   MODULE 4 - SHOWTIMES AND PRICING
   Tables: showtime, showtime_price (+ movie, screen, seat_category, booking_seat)
   Controller: ShowtimeController, helper ShowtimeScheduler (daily timetable), console command showtimes:generate
   ========================================================================================================== */

/* ---------------------------------------------------------------- GET /api/showtimes (public) */

-- [4.01] shows that finished are marked COMPLETED
UPDATE showtime SET show_status = 'COMPLETED' WHERE show_status = 'ON_SALE' AND end_time < ?;   -- ? = now

-- [4.02] shows of the last 35 days and everything ahead
SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
       base_price, show_status, created_by
  FROM showtime WHERE start_time >= ?                 -- ? = now - 35 days
 ORDER BY start_time, showtime_id;

-- [4.03] their prices, one row per seat category
SELECT p.showtime_id, p.seat_category_id, p.price
  FROM showtime_price p JOIN showtime s ON s.showtime_id = p.showtime_id
 WHERE s.start_time >= ?;

-- [4.04] seats held or sold per show (so lists can show "x seats left") - GROUP BY with COUNT
SELECT bs.showtime_id, COUNT(*) AS n
  FROM booking_seat bs JOIN showtime s ON s.showtime_id = bs.showtime_id
 WHERE bs.seat_status IN ('HELD', 'CONFIRMED') AND s.start_time >= ?
 GROUP BY bs.showtime_id;

/* ---------------------------------------------------------------- POST /api/showtimes (ADMIN, MANAGER) */

-- [4.05] the movie must exist and be NOW_SHOWING
SELECT movie_id, title, duration_minutes, movie_status FROM movie WHERE movie_id = ?;

-- [4.06] the screen must exist and be ACTIVE (a manager may only use screens of their own cinema)
SELECT screen_id, cinema_id, screen_status FROM screen WHERE screen_id = ?;

-- [4.07] seat categories and their multipliers (default price = base price x multiplier, rounded to Rs. 10)
SELECT seat_category_id, price_multiplier FROM seat_category ORDER BY seat_category_id;

-- [4.08] lock the screen row so two people cannot schedule overlapping shows at the same moment (inside a transaction)
SELECT screen_id FROM screen WHERE screen_id = ? FOR UPDATE;

-- [4.09] the table allows one row per screen and start time, even for a cancelled show
SELECT showtime_id FROM showtime WHERE screen_id = ? AND start_time = ?;

-- [4.10] overlap check: another active show on the same screen whose time range crosses the new one
--        (also used when editing; the ignored id is 0 when creating)
SELECT showtime_id, start_time, end_time
  FROM showtime
 WHERE screen_id = ? AND show_status <> 'CANCELLED' AND showtime_id <> ?
   AND start_time < ?          -- ? = new end time
   AND end_time > ?            -- ? = new start time
 LIMIT 1;

-- [4.11] the show (end_time = start + movie length + 15 minutes of cleaning)
INSERT INTO showtime (movie_id, screen_id, start_time, end_time, audio_language, subtitle_language, base_price, show_status, created_by)
VALUES (?, ?, ?, ?, ?, ?, ?, 'ON_SALE', ?);

-- [4.12] one price row per seat category (same transaction)
INSERT INTO showtime_price (showtime_id, seat_category_id, price) VALUES (?, ?, ?);

/* ---------------------------------------------------------------- PUT /api/showtimes/{id} */

-- [4.13] the show together with its cinema (for the branch check)
SELECT s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, s.audio_language, s.subtitle_language,
       s.base_price, s.show_status, s.created_by, sc.cinema_id
  FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE s.showtime_id = ?;

-- [4.14] prices before the change (for the audit trail) and after
SELECT seat_category_id, price FROM showtime_price WHERE showtime_id = ?;

-- [4.15] status (ON_SALE / DRAFT) and base price - new prices only affect future bookings, tickets keep their price
UPDATE showtime SET show_status = ?, base_price = ? WHERE showtime_id = ?;

-- [4.16] price per seat category (one UPDATE per category, same transaction)
UPDATE showtime_price SET price = ? WHERE showtime_id = ? AND seat_category_id = ?;

-- [4.17] the show as returned to the browser
SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
       base_price, show_status, created_by
  FROM showtime WHERE showtime_id = ?;
SELECT showtime_id, seat_category_id, price FROM showtime_price WHERE showtime_id = ?;

/* ---------------------------------------------------------------- POST /api/showtimes/{id}/cancel */
/* One transaction: the show is cancelled and every active booking on it is cancelled and refunded. */

-- [4.18] cancel the show
UPDATE showtime SET show_status = 'CANCELLED' WHERE showtime_id = ?;

-- [4.19] lock the active bookings of the show; each one is then cancelled with the queries of
--        Module 6 (queries 6.41 - 6.47: refund payment, booking cancelled, seats released, tickets cancelled, food order cancelled)
SELECT * FROM booking WHERE showtime_id = ? AND booking_status IN ('CONFIRMED', 'PENDING') FOR UPDATE;

/* ---------------------------------------------------------------- ShowtimeScheduler (standard timetable) */
/* 4 shows a day (11:30, 14:45, 18:00, 21:15) on every ACTIVE screen; NOW_SHOWING movies rotate over the slots.
   Runs from GET /api/showtimes, from `php artisan showtimes:generate` and from the ShowtimesSeeder. */

-- [4.20] has this day already got its automatic shows (created_by IS NULL)?
SELECT showtime_id FROM showtime WHERE created_by IS NULL AND start_time >= ? AND start_time < ? LIMIT 1;

-- [4.21] movies that can be scheduled
SELECT movie_id, duration_minutes, language FROM movie WHERE movie_status = 'NOW_SHOWING' ORDER BY movie_id;

-- [4.22] screens and their types (the base price depends on the type)
SELECT screen_id, screen_type, screen_status FROM screen ORDER BY screen_id;

-- [4.23] seat categories
SELECT seat_category_id, price_multiplier FROM seat_category ORDER BY seat_category_id;

-- [4.24] skip a slot that would overlap an existing show on the screen
SELECT showtime_id FROM showtime
 WHERE screen_id = ? AND show_status <> 'CANCELLED' AND start_time < ? AND end_time > ? LIMIT 1;

-- [4.25] create the automatic show (created_by stays NULL)
INSERT INTO showtime (movie_id, screen_id, start_time, end_time, audio_language, subtitle_language, base_price, show_status, created_by)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL);

-- [4.26] and its prices
INSERT INTO showtime_price (showtime_id, seat_category_id, price) VALUES (?, ?, ?);


/* ==========================================================================================================
   MODULE 5 - PROMOTIONS (PROMO CODES)
   Tables: promotion (+ booking to count redemptions)
   Controller: PromotionController. (Checking a code against a basket is in Module 6, queries 6.17 - 6.18.)
   A booking counts as one redemption while its status is CONFIRMED or PENDING.
   ========================================================================================================== */

-- [5.01] GET /api/promotions (public) - codes that can be used right now:
--        active, inside their dates, and not past their usage limit (correlated sub-query)
SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
       p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active
  FROM promotion p
 WHERE p.is_active = 1 AND p.valid_from <= ? AND p.valid_to >= ?      -- ? = now, now
   AND (p.usage_limit_total IS NULL
        OR (SELECT COUNT(*) FROM booking b
             WHERE b.promotion_id = p.promotion_id AND b.booking_status IN ('CONFIRMED', 'PENDING')) < p.usage_limit_total)
 ORDER BY p.valid_to, p.promotion_id;

-- [5.02] GET /api/promotions/all (ADMIN, MANAGER) - every code with the number of redemptions
SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
       p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active,
       (SELECT COUNT(*) FROM booking b
         WHERE b.promotion_id = p.promotion_id AND b.booking_status IN ('CONFIRMED', 'PENDING')) AS used_count
  FROM promotion p
 ORDER BY p.valid_to DESC, p.promotion_id DESC;

-- [5.03] one promotion (used after create/update and before update/delete) - same columns and used_count as 5.02
SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
       p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active,
       (SELECT COUNT(*) FROM booking b
         WHERE b.promotion_id = p.promotion_id AND b.booking_status IN ('CONFIRMED', 'PENDING')) AS used_count
  FROM promotion p WHERE p.promotion_id = ?;

-- [5.04] the code must be unique, ignoring case (0 when creating)
SELECT promotion_id FROM promotion WHERE LOWER(promo_code) = LOWER(?) AND promotion_id <> ?;

-- [5.05] POST /api/promotions (a flat discount has no max_discount; the code is stored in upper case)
INSERT INTO promotion (promo_code, description, discount_type, discount_value, max_discount, min_order_amount,
                       valid_from, valid_to, usage_limit_total, is_active)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?);

-- [5.06] PUT /api/promotions/{id}
UPDATE promotion
   SET promo_code = ?, description = ?, discount_type = ?, discount_value = ?, max_discount = ?,
       min_order_amount = ?, valid_from = ?, valid_to = ?, usage_limit_total = ?, is_active = ?
 WHERE promotion_id = ?;

-- [5.07] DELETE /api/promotions/{id} - refused by the foreign key once a booking used the code ("pause it instead")
DELETE FROM promotion WHERE promotion_id = ?;


/* ==========================================================================================================
   MODULE 6 - BOOKINGS, TICKETS, COUNTER SALES
   Tables: booking, booking_seat, ticket, payment, food_order, order_detail
           (+ showtime, showtime_price, screen, seat, promotion, food_item, user_account)
   Controllers: BookingController, TicketController (queries 6.58 - 6.59), trait BookingHelpers

   Rules enforced by these queries
     - a seat is held for 10 minutes (booking.payment_deadline) and can never be sold twice for the same show:
       booking_seat has a UNIQUE key on (showtime_id, seat_id, active_slot) while the seat is HELD or CONFIRMED
     - every hold is created while the show row is locked (SELECT ... FOR UPDATE, query 6.09)
     - the price of each seat is copied from showtime_price into booking_seat.seat_price (price snapshot)
     - one ticket per confirmed seat; the booking total is recalculated from its rows (queries 6.21 - 6.24)
   Money flow: PENDING (seats HELD) -> pay -> CONFIRMED (seats CONFIRMED, tickets VALID)
               PENDING -> time runs out -> EXPIRED;   CONFIRMED -> cancel -> CANCELLED + REFUND payment
   ========================================================================================================== */

/* ---------------------------------------------------------------- hold expiry (runs before most requests) */

-- [6.01] release the seats of unpaid bookings whose time ran out
UPDATE booking_seat bs JOIN booking b ON b.booking_id = bs.booking_id
   SET bs.seat_status = 'EXPIRED', bs.hold_expires_at = NULL
 WHERE b.booking_status = 'PENDING' AND b.payment_deadline < ? AND bs.seat_status = 'HELD';      -- ? = now

-- [6.02] cancel their food pre-orders
UPDATE food_order o JOIN booking b ON b.booking_id = o.booking_id
   SET o.order_status = 'CANCELLED'
 WHERE b.booking_status = 'PENDING' AND b.payment_deadline < ? AND o.order_status = 'PLACED';

-- [6.03] mark the bookings EXPIRED
UPDATE booking SET booking_status = 'EXPIRED' WHERE booking_status = 'PENDING' AND payment_deadline < ?;

/* ---------------------------------------------------------------- seat map */

-- [6.04] GET /api/showtimes/{id}/taken-seats (public) - seats that cannot be picked
--        (the 2nd parameter is the booking being edited, 0 otherwise, so a customer keeps their own held seats)
SELECT seat_id FROM booking_seat
 WHERE showtime_id = ? AND seat_status IN ('HELD', 'CONFIRMED') AND booking_id <> ?;

/* ---------------------------------------------------------------- lists */

-- [6.05] GET /api/bookings/mine - the customer's latest 200 bookings (ids; the rows come from the bundle queries 6.50 - 6.57)
SELECT booking_id FROM booking WHERE user_id = ? ORDER BY booking_time DESC, booking_id DESC LIMIT 200;

-- [6.06] GET /api/bookings (staff) - bookings of the last N days of the staff member's cinema
SELECT b.booking_id
  FROM booking b
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE (b.booking_time >= ? OR s.start_time >= ?)          -- ? = now - N days (twice)
   AND sc.cinema_id = ?                                    -- [only for MANAGER and BOX_OFFICE; an ADMIN sees every cinema]
 ORDER BY b.booking_time DESC;

-- [6.07] one booking with its cinema and show times (access checks: owner or staff of that cinema)
SELECT b.*, sc.cinema_id, s.start_time, s.end_time
  FROM booking b
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE b.booking_id = ?;

/* ---------------------------------------------------------------- step 1: hold the seats (POST /api/bookings) */

-- [6.08] a customer may have at most 3 unpaid bookings at the same time
SELECT COUNT(*) AS n FROM booking WHERE user_id = ? AND booking_status = 'PENDING';

-- [6.09] inside the transaction: lock the show so two requests cannot grab the same seat at the same moment
SELECT s.showtime_id, s.screen_id, s.start_time, s.end_time, s.show_status, s.base_price, sc.cinema_id
  FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE s.showtime_id = ? FOR UPDATE;

-- [6.10] the chosen seats must belong to the show's screen and be ACTIVE (and, with 6.04, not taken)
SELECT seat_id, seat_category_id, row_label, seat_number, seat_status
  FROM seat WHERE screen_id = ? AND seat_id IN (?, ?, ?);

-- [6.11] unique booking reference such as CM7K2P9QX4 (repeat until unused)
SELECT booking_id FROM booking WHERE booking_reference = ?;

-- [6.12] the booking, PENDING for 10 minutes (booking_channel is WEB for customers, COUNTER for the box office)
INSERT INTO booking (booking_reference, user_id, guest_phone, showtime_id, booking_channel, sold_by_user_id,
                     booking_status, booking_time, payment_deadline)
VALUES (?, ?, ?, ?, ?, ?, 'PENDING', ?, ?);

-- [6.13] price of every seat category for this show (the price snapshot comes from here)
SELECT seat_category_id, price FROM showtime_price WHERE showtime_id = ?;

-- [6.14] one HELD row per seat; the unique key (showtime_id, seat_id, active_slot) rejects a seat that is already
--        HELD or CONFIRMED (SQLSTATE 23000 -> "one of the seats was just taken")
INSERT INTO booking_seat (booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status, hold_expires_at)
VALUES (?, ?, ?, ?, ?, 'HELD', ?);

/* ---------------------------------------------------------------- change seats (PUT /api/bookings/{id}/seats) */

-- [6.15] release the old held seats (the show is locked first with 6.09, the new seats are checked with 6.10 + 6.04)
UPDATE booking_seat SET seat_status = 'CANCELLED', hold_expires_at = NULL WHERE booking_id = ? AND seat_status = 'HELD';

-- [6.16] restart the 10 minute clock, then insert the new seats with 6.13 + 6.14
UPDATE booking SET payment_deadline = ? WHERE booking_id = ?;

/* ---------------------------------------------------------------- promo code (POST / DELETE /api/bookings/{id}/promo) */

-- [6.17] find the code, ignoring case; then the application checks is_active, valid_from, valid_to and min_order_amount
SELECT * FROM promotion WHERE LOWER(promo_code) = LOWER(?);

-- [6.18] usage limit: redemptions by other bookings
SELECT COUNT(*) AS n FROM booking
 WHERE promotion_id = ? AND booking_status IN ('CONFIRMED', 'PENDING') AND booking_id <> ?;

-- [6.19] attach the code to the booking (then recalculate with 6.21 - 6.24)
UPDATE booking SET promotion_id = ? WHERE booking_id = ?;

-- [6.20] remove the code
UPDATE booking SET promotion_id = NULL WHERE booking_id = ?;

-- [6.20b] before paying: the code on the booking is read again and re-checked with 6.17 - 6.18
SELECT promo_code FROM promotion WHERE promotion_id = ?;

/* ---------------------------------------------------------------- totals (recalc, after every change) */

-- [6.21] ticket subtotal = price snapshots of the live seats
SELECT COALESCE(SUM(seat_price), 0) AS s FROM booking_seat
 WHERE booking_id = ? AND seat_status IN ('HELD', 'CONFIRMED');

-- [6.22] food subtotal = food orders that are not cancelled
SELECT COALESCE(SUM(total_amount), 0) AS s FROM food_order WHERE booking_id = ? AND order_status <> 'CANCELLED';

-- [6.23] the promotion of the booking (the discount is computed from it: percent or flat, capped by max_discount,
--        0 below min_order_amount, never more than the amount)
SELECT p.* FROM promotion p JOIN booking b ON b.promotion_id = p.promotion_id WHERE b.booking_id = ?;

-- [6.24] store the four amounts (total = tickets + food - discount, never below 0)
UPDATE booking SET ticket_subtotal = ?, food_subtotal = ?, discount_amount = ?, total_amount = ? WHERE booking_id = ?;

/* ---------------------------------------------------------------- food pre-order (PUT /api/bookings/{id}/food) */

-- [6.25] the current food order of the booking
SELECT food_order_id FROM food_order WHERE booking_id = ? AND order_status <> 'CANCELLED' LIMIT 1;

-- [6.26] an empty basket removes the order
DELETE FROM order_detail WHERE food_order_id = ?;
DELETE FROM food_order WHERE food_order_id = ?;

-- [6.27] the chosen items must exist and be AVAILABLE
SELECT food_item_id, item_name, current_price, availability_status FROM food_item WHERE food_item_id IN (?, ?, ?);

-- [6.28] create the order (or reuse the existing one and clear its lines with the first DELETE of 6.26)
INSERT INTO food_order (booking_id, order_time, order_status, total_amount) VALUES (?, ?, 'PLACED', 0);

-- [6.29] one line per item, with the price snapshot (line_total is a generated column: quantity * unit_price)
INSERT INTO order_detail (food_order_id, food_item_id, quantity, unit_price) VALUES (?, ?, ?, ?);

-- [6.30] order total
UPDATE food_order SET total_amount = ? WHERE food_order_id = ?;

/* ---------------------------------------------------------------- step 3: pay (POST /api/bookings/{id}/pay) */

-- [6.31] inside the transaction: lock the booking, it must still be PENDING
SELECT * FROM booking WHERE booking_id = ? FOR UPDATE;

-- [6.32] the amount to charge
SELECT total_amount FROM booking WHERE booking_id = ?;

-- [6.33] the payment attempt (SUCCESS or FAILED; a failed attempt is kept for auditing; CASH only at the counter)
INSERT INTO payment (booking_id, payment_type, amount, payment_method, payment_status, transaction_reference,
                     processed_by_user_id, created_at, paid_at)
VALUES (?, 'PAYMENT', ?, ?, ?, ?, ?, ?, ?);

/* ---------------------------------------------------------------- confirm: PENDING -> CONFIRMED + tickets */

-- [6.34] confirm the booking
UPDATE booking SET booking_status = 'CONFIRMED', payment_deadline = NULL WHERE booking_id = ?;

-- [6.35] the seats that were held ...
SELECT booking_seat_id FROM booking_seat WHERE booking_id = ? AND seat_status = 'HELD';

-- [6.36] ... become CONFIRMED
UPDATE booking_seat SET seat_status = 'CONFIRMED', hold_expires_at = NULL WHERE booking_id = ? AND seat_status = 'HELD';

-- [6.37] a unique 16 character ticket code (repeat until unused)
SELECT ticket_id FROM ticket WHERE ticket_code = ?;

-- [6.38] one ticket per seat
INSERT INTO ticket (booking_seat_id, ticket_code, ticket_status, issued_at) VALUES (?, ?, 'VALID', ?);

-- [6.39] the food order becomes a real order for the kitchen
UPDATE food_order SET order_status = 'PLACED' WHERE booking_id = ? AND order_status <> 'CANCELLED';

/* ---------------------------------------------------------------- cancel and refund (POST /api/bookings/{id}/cancel) */

-- [6.40] tickets that were already used cannot be cancelled
SELECT COUNT(*) AS n
  FROM ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
 WHERE bs.booking_id = ? AND t.ticket_status = 'USED';

-- [6.41] what was paid and what was already refunded
SELECT COALESCE(SUM(CASE WHEN payment_type = 'PAYMENT' THEN amount END), 0) AS paid,
       COALESCE(SUM(CASE WHEN payment_type = 'REFUND'  THEN amount END), 0) AS refunded
  FROM payment WHERE booking_id = ? AND payment_status = 'SUCCESS';

-- [6.42] the refund goes back by the original payment method
SELECT payment_method FROM payment
 WHERE booking_id = ? AND payment_type = 'PAYMENT' AND payment_status = 'SUCCESS' ORDER BY payment_id LIMIT 1;

-- [6.43] the refund (paid - already refunded)
INSERT INTO payment (booking_id, payment_type, amount, payment_method, payment_status, transaction_reference,
                     processed_by_user_id, created_at, paid_at)
VALUES (?, 'REFUND', ?, ?, 'SUCCESS', ?, ?, ?, ?);

-- [6.44] the booking is cancelled ...
UPDATE booking SET booking_status = 'CANCELLED', cancelled_at = ? WHERE booking_id = ?;

-- [6.45] ... its seats are freed (the unique key no longer blocks them) ...
UPDATE booking_seat SET seat_status = 'CANCELLED', hold_expires_at = NULL
 WHERE booking_id = ? AND seat_status IN ('HELD', 'CONFIRMED');

-- [6.46] ... its unused tickets are cancelled ...
UPDATE ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
   SET t.ticket_status = 'CANCELLED'
 WHERE bs.booking_id = ? AND t.ticket_status = 'VALID';

-- [6.47] ... and food that was not collected is cancelled
UPDATE food_order SET order_status = 'CANCELLED' WHERE booking_id = ? AND order_status <> 'COLLECTED';

/* ---------------------------------------------------------------- box office (POST /api/counter/sale) */

-- [6.48] which cinema does the show belong to (staff may only sell for their own cinema)
SELECT sc.cinema_id FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id WHERE s.showtime_id = ?;

-- [6.49] one transaction: hold (6.09 - 6.14, channel COUNTER, guest phone instead of a user) + food (6.25 - 6.30)
--        + recalc (6.21 - 6.24) + payment (6.32 - 6.33, processed_by = the staff member) + confirm (6.34 - 6.39).
--        The booking row is read back for the payment:
SELECT * FROM booking WHERE booking_id = ?;

/* ---------------------------------------------------------------- the answer sent to the browser (bundle) */
/* ? = the booking ids of the answer; every table is read with one query. */

-- [6.50] bookings with customer and seller names
SELECT b.booking_id, b.booking_reference, b.user_id, b.guest_phone, b.showtime_id, b.booking_channel, b.sold_by_user_id,
       b.promotion_id, b.ticket_subtotal, b.food_subtotal, b.discount_amount, b.total_amount, b.booking_status,
       b.booking_time, b.payment_deadline, b.cancelled_at, u.full_name AS customer_name, u.email AS customer_email,
       sl.full_name AS seller_name
  FROM booking b
  LEFT JOIN user_account u ON u.user_id = b.user_id
  LEFT JOIN user_account sl ON sl.user_id = b.sold_by_user_id
 WHERE b.booking_id IN (?, ?, ?) ORDER BY b.booking_time DESC, b.booking_id DESC;

-- [6.51] the shows of those bookings (sub-query)
SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
       base_price, show_status, created_by
  FROM showtime WHERE showtime_id IN (SELECT showtime_id FROM booking WHERE booking_id IN (?, ?, ?));

-- [6.52] their prices
SELECT showtime_id, seat_category_id, price FROM showtime_price
 WHERE showtime_id IN (SELECT showtime_id FROM booking WHERE booking_id IN (?, ?, ?));

-- [6.53] seats
SELECT booking_seat_id, booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status, hold_expires_at
  FROM booking_seat WHERE booking_id IN (?, ?, ?) ORDER BY booking_seat_id;

-- [6.54] tickets
SELECT t.ticket_id, t.booking_seat_id, t.ticket_code, t.ticket_status, t.issued_at, t.checked_in_at, t.checked_in_by_user_id
  FROM ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
 WHERE bs.booking_id IN (?, ?, ?) ORDER BY t.ticket_id;

-- [6.55] payments
SELECT payment_id, booking_id, payment_type, amount, payment_method, payment_status, transaction_reference,
       processed_by_user_id, created_at, paid_at
  FROM payment WHERE booking_id IN (?, ?, ?) ORDER BY payment_id;

-- [6.56] food orders
SELECT food_order_id, booking_id, order_time, order_status, total_amount
  FROM food_order WHERE booking_id IN (?, ?, ?) ORDER BY food_order_id;

-- [6.57] food order lines
SELECT d.order_detail_id, d.food_order_id, d.food_item_id, d.quantity, d.unit_price, d.line_total
  FROM order_detail d JOIN food_order o ON o.food_order_id = d.food_order_id
 WHERE o.booking_id IN (?, ?, ?) ORDER BY d.order_detail_id;

/* ---------------------------------------------------------------- tickets and check-in (TicketController, staff only) */

-- [6.58] GET /api/tickets/{code} and POST /api/tickets/check-in - find a ticket by its code (spaces removed, upper case)
--        with its seat, booking, show and cinema (the cinema keeps staff to their own cinema)
SELECT t.ticket_id, t.booking_seat_id, t.ticket_code, t.ticket_status, t.issued_at, t.checked_in_at, t.checked_in_by_user_id,
       bs.booking_id, bs.seat_id, se.row_label, se.seat_number, b.booking_reference, b.booking_status,
       s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, sc.cinema_id
  FROM ticket t
  JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
  JOIN seat se ON se.seat_id = bs.seat_id
  JOIN booking b ON b.booking_id = bs.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE t.ticket_code = ?;

-- [6.59] POST /api/tickets/check-in - admit the guest. The status test inside the UPDATE keeps two scanners from
--        admitting the same ticket twice (affected rows must be 1). Allowed once, on the show day, for a CONFIRMED booking.
UPDATE ticket SET ticket_status = 'USED', checked_in_at = ?, checked_in_by_user_id = ?
 WHERE ticket_id = ? AND ticket_status = 'VALID';

-- (after both calls the answer is the bundle of the booking: queries 6.50 - 6.57)


/* ==========================================================================================================
   MODULE 7 - PAYMENTS AND REFUNDS LEDGER (read only)
   Tables: payment (+ booking, showtime, screen, user_account)
   Controller: PaymentController   (ADMIN, MANAGER; a manager only sees the payments of their own cinema)
   The rows are written by Module 6: payments by query 6.33, refunds by query 6.43 (cancel booking / cancel show).
   Shared filter of the three queries below:  p.created_at >= ?   [AND sc.cinema_id = ?  for a manager]
   ========================================================================================================== */

-- [7.01] GET /api/payments?days=30 - the ledger rows (every attempt, failed ones included), newest first
SELECT p.payment_id, p.booking_id, b.booking_reference, p.payment_type, p.amount, p.payment_method, p.payment_status,
       p.transaction_reference, p.processed_by_user_id, p.created_at, p.paid_at,
       sc.cinema_id, b.user_id, b.guest_phone, u.full_name AS customer_name, pr.full_name AS processed_by_name
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
  LEFT JOIN user_account u ON u.user_id = b.user_id
  LEFT JOIN user_account pr ON pr.user_id = p.processed_by_user_id
 WHERE p.created_at >= ?                       -- ? = start of the period (AND sc.cinema_id = ? for a manager)
 ORDER BY p.created_at DESC, p.payment_id DESC
 LIMIT 2000;

-- [7.02] totals over the whole period (not only the 2000 rows): collected, refunded, number of payments, failed attempts
SELECT COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS gross,
       COALESCE(SUM(CASE WHEN p.payment_type = 'REFUND'  AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS refunds,
       COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN 1 ELSE 0 END), 0) AS payments_count,
       COALESCE(SUM(CASE WHEN p.payment_status = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE p.created_at >= ?;                      -- net revenue = gross - refunds (computed by the controller)

-- [7.03] collected money per payment method (GROUP BY)
SELECT p.payment_method, SUM(p.amount) AS amount, COUNT(*) AS payments
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE p.created_at >= ? AND p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS'
 GROUP BY p.payment_method
 ORDER BY amount DESC;

/* ==========================================================================================================
   MODULE 8 - FOOD MENU AND FOOD ORDERS
   Tables: food_item, food_order, order_detail (+ booking, showtime, screen)
   Controller: FoodController. Customers create the orders while booking (Module 6, queries 6.25 - 6.30);
   the price of each line is copied into order_detail.unit_price, so a later menu price change never changes an old order.
   ========================================================================================================== */

-- [8.01] GET /api/food (public) - the menu
SELECT f.food_item_id, f.item_name, f.category, f.description, f.emoji, f.current_price, f.availability_status
  FROM food_item f ORDER BY f.food_item_id;

-- [8.02] GET /api/food/all (ADMIN, MANAGER) - the menu with the units sold of each item (correlated sub-query)
SELECT f.food_item_id, f.item_name, f.category, f.description, f.emoji, f.current_price, f.availability_status,
       COALESCE((SELECT SUM(d.quantity)
                   FROM order_detail d
                   JOIN food_order o ON o.food_order_id = d.food_order_id
                   JOIN booking b ON b.booking_id = o.booking_id
                  WHERE d.food_item_id = f.food_item_id AND o.order_status <> 'CANCELLED' AND b.booking_status = 'CONFIRMED'), 0) AS units_sold
  FROM food_item f ORDER BY f.food_item_id;

-- [8.03] one item (before update/delete, and after create/update)
SELECT food_item_id, item_name, category, description, emoji, current_price, availability_status
  FROM food_item WHERE food_item_id = ?;

-- [8.04] item_name is UNIQUE: friendly check (0 when creating)
SELECT food_item_id FROM food_item WHERE item_name = ? AND food_item_id <> ?;

-- [8.05] POST /api/food
INSERT INTO food_item (item_name, category, description, emoji, current_price, availability_status) VALUES (?, ?, ?, ?, ?, ?);

-- [8.06] PUT /api/food/{id}
UPDATE food_item
   SET item_name = ?, category = ?, description = ?, emoji = ?, current_price = ?, availability_status = ?
 WHERE food_item_id = ?;

-- [8.07] DELETE /api/food/{id} - refused by the foreign key once the item was ordered ("mark it as sold out instead")
DELETE FROM food_item WHERE food_item_id = ?;

-- [8.08] PUT /api/food-orders/{id}/status - the order with its booking status and cinema
--        (the order must belong to a CONFIRMED booking, not be CANCELLED, and the staff member must work at that cinema)
SELECT o.food_order_id, o.booking_id, o.order_status, b.booking_status, sc.cinema_id
  FROM food_order o
  JOIN booking b ON b.booking_id = o.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE o.food_order_id = ?;

-- [8.09] move the order one step: PLACED -> PREPARING -> READY -> COLLECTED. The old status is part of the WHERE
--        clause, so two screens pressing the button together move it only once (affected rows must be 1).
UPDATE food_order SET order_status = ? WHERE food_order_id = ? AND order_status = ?;

-- (the answer is the bundle of the booking: queries 6.50 - 6.57)


/* ==========================================================================================================
   MODULE 9 - DASHBOARD AND REPORTS (read only)
   Tables: payment, booking, booking_seat, showtime, screen, seat, cinema, movie, user_account,
           food_order, order_detail, food_item, promotion
   Controller: ReportController
     GET /api/reports/dashboard            ADMIN, MANAGER, BOX_OFFICE
     GET /api/reports/summary?days=30      ADMIN, MANAGER   (days = 0 means all time)
   Every figure is an aggregate query (COUNT / SUM / AVG, GROUP BY, HAVING, sub-queries) that runs in the database.
   Money rules: revenue = SUCCESS payments - SUCCESS refunds, by the date of the payment.
                tickets and food count CONFIRMED bookings only, by the date of the booking.
   Cinema filter: for MANAGER / BOX_OFFICE every query gets  "AND sc.cinema_id = ?"  (their own cinema);
                  an ADMIN sees all cinemas, so the condition is left out. For "all time" the period condition
                  (p.created_at >= ?, b.booking_time >= ?, s.start_time >= ?) is left out as well.
   ========================================================================================================== */

/* ---------------------------------------------------------------- dashboard */

-- [9.01] upcoming bookings: confirmed, the show has not started yet
SELECT COUNT(*) AS n
  FROM booking b
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE b.booking_status = 'CONFIRMED' AND s.start_time > ?;           -- ? = now   [AND sc.cinema_id = ?]

-- [9.02] average occupancy of the shows on sale in the next 48 hours: sold seats / active seats of the screen
--        (two correlated sub-queries inside a derived table, then AVG)
SELECT AVG(x.pct) AS pct FROM (
    SELECT 100 * (SELECT COUNT(*) FROM booking_seat bs
                   WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED'))
               / NULLIF((SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE'), 0) AS pct
      FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
     WHERE s.show_status = 'ON_SALE' AND s.start_time > ? AND s.start_time < ?     -- now, now + 48 h  [AND sc.cinema_id = ?]
) x;

-- [9.03] revenue by cinema, last 30 days (administrators only) - net of refunds
SELECT c.cinema_name,
       SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS value
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
  JOIN cinema c ON c.cinema_id = sc.cinema_id
 WHERE p.payment_status = 'SUCCESS' AND p.created_at >= ?              -- ? = start of the period
 GROUP BY c.cinema_id, c.cinema_name
 ORDER BY value DESC;

-- [9.04] the 7 latest bookings
SELECT b.booking_id, b.booking_reference, b.total_amount, b.booking_status, b.booking_time, m.title AS movie_title
  FROM booking b
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
  JOIN movie m ON m.movie_id = s.movie_id
 WHERE 1 = 1                                                           -- [AND sc.cinema_id = ?]
 ORDER BY b.booking_time DESC, b.booking_id DESC
 LIMIT 7;

-- [9.05] today's shows with capacity and seats taken (two correlated COUNT sub-queries)
SELECT s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, s.show_status, m.title AS movie_title,
       sc.screen_name, c.cinema_id, c.cinema_name,
       (SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE') AS capacity,
       (SELECT COUNT(*) FROM booking_seat bs
         WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED')) AS taken
  FROM showtime s
  JOIN screen sc ON sc.screen_id = s.screen_id
  JOIN cinema c ON c.cinema_id = sc.cinema_id
  JOIN movie m ON m.movie_id = s.movie_id
 WHERE DATE(s.start_time) = ? AND s.show_status <> 'CANCELLED'         -- ? = today   [AND sc.cinema_id = ?]
 ORDER BY s.start_time, s.showtime_id;

/* ---------------------------------------------------------------- queries shared by dashboard and summary */

-- [9.06] net revenue per day (days without sales are filled with 0 by the controller)
SELECT DATE(p.created_at) AS d,
       SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS value
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE p.payment_status = 'SUCCESS' AND p.created_at >= ?              -- [AND sc.cinema_id = ?]
 GROUP BY DATE(p.created_at);

-- [9.07] tickets sold per day
SELECT DATE(b.booking_time) AS d, COUNT(*) AS n
  FROM booking_seat bs
  JOIN booking b ON b.booking_id = bs.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED' AND b.booking_time >= ?   -- [AND sc.cinema_id = ?]
 GROUP BY DATE(b.booking_time);

-- [9.08] collected money per payment method
SELECT p.payment_method AS label, SUM(p.amount) AS value
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS'
   AND p.created_at >= ?                                               -- [AND sc.cinema_id = ?]
 GROUP BY p.payment_method
 ORDER BY value DESC;

-- [9.09] tickets sold per movie
SELECT m.title AS label, COUNT(*) AS value
  FROM booking_seat bs
  JOIN booking b ON b.booking_id = bs.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
  JOIN movie m ON m.movie_id = s.movie_id
 WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED'
   AND b.booking_time >= ?                                             -- [AND sc.cinema_id = ?]
 GROUP BY m.movie_id, m.title
 ORDER BY value DESC, m.title;

-- [9.10] food sales per item: units and revenue (orders that were not cancelled, confirmed bookings)
SELECT f.item_name AS label, SUM(d.quantity) AS value, SUM(d.line_total) AS revenue
  FROM order_detail d
  JOIN food_order o ON o.food_order_id = d.food_order_id
  JOIN food_item f ON f.food_item_id = d.food_item_id
  JOIN booking b ON b.booking_id = o.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE o.order_status <> 'CANCELLED' AND b.booking_status = 'CONFIRMED'
   AND b.booking_time >= ?                                             -- [AND sc.cinema_id = ?]
 GROUP BY f.food_item_id, f.item_name
 ORDER BY value DESC, f.item_name;

/* ---------------------------------------------------------------- summary report */

-- [9.11] money totals of the period: collected, refunded, failed attempts, number of payments
SELECT COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS gross,
       COALESCE(SUM(CASE WHEN p.payment_type = 'REFUND'  AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS refunds,
       COALESCE(SUM(CASE WHEN p.payment_status = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed,
       COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN 1 ELSE 0 END), 0) AS payments
  FROM payment p
  JOIN booking b ON b.booking_id = p.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE 1 = 1 AND p.created_at >= ?;                                    -- [AND sc.cinema_id = ?]

-- [9.12] tickets sold in the period
SELECT COUNT(*) AS n
  FROM booking_seat bs
  JOIN booking b ON b.booking_id = bs.booking_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED' AND b.booking_time >= ?;

-- [9.13] top customers: customers who spent MORE than the average customer - GROUP BY + HAVING with a sub-query
SELECT u.user_id, u.full_name, COUNT(*) AS bookings, SUM(b.total_amount) AS spent
  FROM booking b
  JOIN user_account u ON u.user_id = b.user_id
  JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL AND b.booking_time >= ?
 GROUP BY u.user_id, u.full_name
HAVING SUM(b.total_amount) >= (
       SELECT AVG(t.spent) FROM (
           SELECT SUM(b.total_amount) AS spent
             FROM booking b
             JOIN showtime s ON s.showtime_id = b.showtime_id
             JOIN screen sc ON sc.screen_id = s.screen_id
            WHERE b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL AND b.booking_time >= ?
            GROUP BY b.user_id) t)
 ORDER BY spent DESC, u.user_id
 LIMIT 10;

-- [9.14] the average spend per customer shown next to that list
SELECT AVG(t.spent) AS average FROM (
    SELECT SUM(b.total_amount) AS spent
      FROM booking b
      JOIN showtime s ON s.showtime_id = b.showtime_id
      JOIN screen sc ON sc.screen_id = s.screen_id
     WHERE b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL AND b.booking_time >= ?
     GROUP BY b.user_id) t;

-- [9.15] average occupancy by start time (shows that started, or start within 2 days)
SELECT x.slot, AVG(x.pct) AS pct FROM (
    SELECT TIME_FORMAT(s.start_time, '%H:%i') AS slot,
           100 * (SELECT COUNT(*) FROM booking_seat bs
                   WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED'))
               / NULLIF((SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE'), 0) AS pct
      FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
     WHERE s.show_status NOT IN ('CANCELLED', 'DRAFT') AND s.start_time <= ? AND s.start_time >= ?   -- now + 2 days, period start
) x
GROUP BY x.slot ORDER BY x.slot;

-- [9.16] revenue by cinema for the period (administrators only) - the same query as 9.03 with the chosen period

-- [9.17] every promo code with its redemptions and the discount given (LEFT JOIN to a derived table keeps unused codes)
SELECT p.promotion_id, p.promo_code, COUNT(b.booking_id) AS uses, COALESCE(SUM(b.discount_amount), 0) AS discount
  FROM promotion p
  LEFT JOIN (SELECT b.booking_id, b.promotion_id, b.discount_amount
               FROM booking b
               JOIN showtime s ON s.showtime_id = b.showtime_id
               JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE b.booking_status = 'CONFIRMED'                     -- [AND sc.cinema_id = ?]
            ) b ON b.promotion_id = p.promotion_id
 GROUP BY p.promotion_id, p.promo_code
 ORDER BY uses DESC, p.promotion_id;


/* ==========================================================================================================
   SEEDERS - the queries that fill an empty database with demo data  (php artisan db:seed)
   Files: backend/database/seeders/*.php. The default seeders can overwrite existing screens and movies.
   Use DemoDataSeeder (S.20 onwards) for the additive local import. Values are supplied by PHP.
   ========================================================================================================== */

/* ---------------------------------------------------------------- UsersSeeder (module 1) */

-- [S.01] the 3 cinemas
INSERT INTO cinema (cinema_id, cinema_name, city, address, contact_number, cinema_status)
VALUES (?, ?, ?, ?, ?, 'ACTIVE')
ON DUPLICATE KEY UPDATE cinema_name = VALUES(cinema_name), city = VALUES(city),
                        address = VALUES(address), contact_number = VALUES(contact_number);

-- [S.02] demo accounts: customers, admin, managers, box office (the password hash is bcrypt of "demo1234")
INSERT INTO user_account (user_id, role, cinema_id, full_name, email, phone, password_hash, account_status, created_at, last_login_at)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL 1 DAY))
ON DUPLICATE KEY UPDATE user_id = user_id;

/* ---------------------------------------------------------------- MoviesSeeder (module 2) */

-- [S.03] genres
INSERT INTO genre (genre_id, genre_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE genre_name = VALUES(genre_name);

-- [S.04] movies (release dates are relative to today; on a repeat run the descriptive columns are refreshed)
INSERT INTO movie (movie_id, title, duration_minutes, release_date, language, content_rating, director,
                   cast_members, synopsis, poster_url, trailer_url, movie_status, created_at)
VALUES (?, ?, ?, DATE_ADD(CURDATE(), INTERVAL ? DAY), ?, ?, ?, ?, ?, NULL, ?, ?, DATE_ADD(CURDATE(), INTERVAL ? DAY))
ON DUPLICATE KEY UPDATE title = VALUES(title), duration_minutes = VALUES(duration_minutes), language = VALUES(language),
                        content_rating = VALUES(content_rating), director = VALUES(director) /* ... */;

-- [S.05] movie <-> genre links
INSERT IGNORE INTO movie_genre (movie_id, genre_id) VALUES (?, ?);

-- [S.06] sample reviews
INSERT INTO movie_review (movie_id, user_id, rating, review_text, created_at)
VALUES (?, ?, ?, ?, DATE_ADD(DATE_ADD(CURDATE(), INTERVAL ? DAY), INTERVAL 20 HOUR))
ON DUPLICATE KEY UPDATE rating = VALUES(rating), review_text = VALUES(review_text);

/* ---------------------------------------------------------------- VenuesSeeder (module 3) */

-- [S.07] seat categories
INSERT INTO seat_category (seat_category_id, category_name, price_multiplier) VALUES (?, ?, ?)
ON DUPLICATE KEY UPDATE category_name = VALUES(category_name);

-- [S.08] the 6 demo screens
INSERT INTO screen (screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats)
VALUES (?, ?, ?, ?, 'ACTIVE', ?, ?, ?)
ON DUPLICATE KEY UPDATE cinema_id = VALUES(cinema_id), screen_name = VALUES(screen_name), screen_type = VALUES(screen_type),
                        rows_count = VALUES(rows_count), columns_count = VALUES(columns_count), total_seats = VALUES(total_seats);

-- [S.09] the seats of the demo screens are rebuilt, but only while nothing has been booked yet
SELECT COUNT(*) AS n FROM booking_seat;
DELETE FROM seat WHERE screen_id BETWEEN 1 AND 6;

-- [S.10] one row per seat
INSERT IGNORE INTO seat (seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status)
VALUES (?, ?, ?, ?, ?, 'ACTIVE');

/* ---------------------------------------------------------------- ShowtimesSeeder (module 4) */
-- Calls ShowtimeScheduler::generateDay for 29 days back and 6 days ahead: queries 4.20 - 4.26.

/* ---------------------------------------------------------------- PromotionsSeeder (module 5) */

-- [S.11] promo codes with dates relative to today
INSERT IGNORE INTO promotion (promotion_id, promo_code, description, discount_type, discount_value, max_discount,
                              min_order_amount, valid_from, valid_to, usage_limit_total, is_active)
VALUES (?, ?, ?, ?, ?, ?, ?,
        TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL ? DAY), '00:00:00'),
        TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL ? DAY), '23:00:00'), ?, ?);

/* ---------------------------------------------------------------- FoodSeeder (module 8) */

-- [S.12] the food menu
INSERT IGNORE INTO food_item (food_item_id, item_name, category, description, emoji, current_price, availability_status)
VALUES (?, ?, ?, ?, ?, ?, ?);

-- [S.13] older databases get the emoji column filled
UPDATE food_item SET emoji = ? WHERE food_item_id = ? AND emoji IS NULL;

/* ---------------------------------------------------------------- HistorySeeder (module 9: a month of sample sales) */
/* The default run requires an empty booking table. DemoDataSeeder uses S.24 instead of S.14 and
   restricts sales to new screens. Both read the data below and write thousands of rows
   with multi-row INSERTs (300 rows per statement) inside one transaction. */

-- [S.14] guard: only seed an empty booking table
SELECT COUNT(*) AS n FROM booking;

-- [S.15] who can buy and who sells
SELECT user_id FROM user_account WHERE role = 'CUSTOMER' AND account_status = 'ACTIVE' ORDER BY user_id;
SELECT user_id, role, cinema_id FROM user_account
 WHERE role IN ('BOX_OFFICE', 'MANAGER') AND account_status = 'ACTIVE' AND cinema_id IS NOT NULL
 ORDER BY role = 'BOX_OFFICE' DESC, user_id;

-- [S.16] promotions, food, seats and prices to build realistic bookings from
SELECT p.promotion_id, p.discount_type, p.discount_value, p.max_discount, p.min_order_amount,
       p.valid_from, p.valid_to, p.usage_limit_total,
       (SELECT COUNT(*) FROM booking b WHERE b.promotion_id = p.promotion_id
          AND b.booking_status IN ('PENDING', 'CONFIRMED')) AS uses_count
  FROM promotion p WHERE p.is_active = 1 ORDER BY p.promotion_id LIMIT 4;
SELECT food_item_id, current_price FROM food_item WHERE availability_status = 'AVAILABLE' ORDER BY food_item_id;
SELECT seat_id, screen_id, seat_category_id FROM seat WHERE seat_status = 'ACTIVE' ORDER BY seat_id;
SELECT showtime_id, seat_category_id, price FROM showtime_price;

-- [S.17] the shows of the last 30 days and the next 24 hours (7 days for the additive import)
SELECT s.showtime_id, s.screen_id, s.start_time, s.end_time, sc.cinema_id
  FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
 WHERE s.show_status IN ('ON_SALE', 'COMPLETED') AND s.start_time >= ? AND s.start_time <= ?
 ORDER BY s.start_time, s.showtime_id;

-- [S.18] next free ids (the rows are inserted with explicit ids)
SELECT COALESCE(MAX(booking_id), 0) + 1 AS n FROM booking;
-- (the same for booking_seat, ticket, payment, food_order and order_detail)

-- [S.19] the generated rows, 300 per statement: INSERT INTO <table> (<columns>) VALUES (...), (...), ...
--        tables: booking, booking_seat, ticket, payment, food_order, order_detail (same columns as queries 6.12 - 6.43)

/* ---------------------------------------------------------------- DemoDataSeeder (local or testing only)
   php artisan db:seed --class=DemoDataSeeder. S.20 - S.26 run in one transaction. */

-- [S.20] stop if this import is recorded; otherwise get the branches and films eligible for scheduling
SELECT audit_id FROM audit_log WHERE entity_name = 'DemoDataSeeder' AND entity_id = 'v1' AND action = 'SEED' LIMIT 1;
SELECT cinema_id, city FROM cinema WHERE cinema_status = 'ACTIVE' ORDER BY cinema_id;
SELECT movie_id, duration_minutes, language, release_date FROM movie WHERE movie_status = 'NOW_SHOWING' ORDER BY movie_id;

-- [S.21] only call FoodSeeder (S.12-S.13) / PromotionsSeeder (S.11) if the corresponding table is empty
SELECT 1 FROM food_item LIMIT 1;
SELECT 1 FROM promotion LIMIT 1;

-- [S.22] original demo customers and new reporting accounts (customers + box office)
SELECT user_id FROM user_account WHERE role = 'CUSTOMER' AND account_status = 'ACTIVE'
   AND email IN ('ali.raza@example.com','sara.khan@example.com','hamza.ahmed@example.com',
                 'ayesha.malik@example.com','usman.tariq@example.com') ORDER BY user_id;
INSERT INTO user_account (full_name, email, role, cinema_id, password_hash, created_at)
VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 90 DAY));

-- [S.23] new halls and seats only; schedule released movies with the standard scheduler (module 4)
INSERT INTO screen (cinema_id, screen_name, screen_type, rows_count, columns_count, total_seats)
VALUES (?, ?, ?, ?, ?, ?);
INSERT INTO seat (screen_id, seat_category_id, row_label, seat_number) VALUES (?, ?, ?, ?);

-- [S.24] abort if these halls already have sales. S.16-S.19 then generate sales only for these screen IDs.
SELECT 1 FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id
 WHERE s.screen_id IN (?, ?, ?, ?, ?, ?) LIMIT 1;

-- [S.25] up to three reviews per movie, only from customers who used tickets and have not already reviewed it
SELECT s.movie_id, b.user_id, MIN(s.end_time) AS watched_at
  FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id
  JOIN booking_seat bs ON bs.booking_id = b.booking_id
  JOIN ticket t ON t.booking_seat_id = bs.booking_seat_id
  LEFT JOIN movie_review r ON r.movie_id = s.movie_id AND r.user_id = b.user_id
 WHERE s.screen_id IN (?, ?, ?, ?, ?, ?) AND s.end_time < DATE_SUB(NOW(), INTERVAL 1 HOUR)
   AND b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL
   AND t.ticket_status = 'USED' AND r.review_id IS NULL
 GROUP BY s.movie_id, b.user_id ORDER BY s.movie_id, watched_at, b.user_id;
INSERT INTO movie_review (movie_id, user_id, rating, review_text, created_at)
VALUES (?, ?, ?, ?, DATE_ADD(?, INTERVAL 1 HOUR));

-- [S.26] record the new screen IDs, show count and sample booking prefix for the next run
INSERT INTO audit_log (action, entity_name, entity_id, new_value) VALUES ('SEED', 'DemoDataSeeder', 'v1', ?);
