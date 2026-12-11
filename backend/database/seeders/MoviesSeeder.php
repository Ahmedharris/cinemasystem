<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Module 2 seed data: genres, the nine demo movies and their reviews.
 * Ids match the front-end demo data so showtimes/bookings (not connected yet) keep pointing at the right movie.
 * Needs UsersSeeder first (reviews belong to customers 1-5). Safe to run more than once.
 */
class MoviesSeeder extends Seeder
{
    public function run(): void
    {
        $genres = ['Action', 'Comedy', 'Drama', 'Horror', 'Sci-Fi', 'Romance', 'Animation', 'Thriller'];
        foreach ($genres as $i => $name) {
            DB::insert(
                'INSERT INTO genre (genre_id, genre_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE genre_name = VALUES(genre_name)',
                [$i + 1, $name]
            );
        }

        // id, title, minutes, release offset (days from today), language, rating, director, cast, genre ids, status, synopsis
        $movies = [
            [1, 'Midnight Pursuit', 128, -21, 'English', 'PG-13', 'Daniel Ruiz', 'Marcus Hale, Elena Park, Tariq Aziz', [1, 8], 'NOW_SHOWING',
                "A retired getaway driver is pulled back into the city's underworld for one last night run that will decide who owns the streets."],
            [2, 'Laugh Riot', 105, -14, 'Urdu', 'PG', 'Faisal Qureshi', 'Imran Siddiqui, Hina Javed, Nabeel Raza', [2], 'NOW_SHOWING',
                'Three mismatched cousins accidentally take over a failing wedding hall and must save it before the biggest wedding of the season.'],
            [3, 'Orbit Zero', 142, -35, 'English', 'PG-13', 'Mara Lindqvist', 'Jonah Reyes, Priya Nair, Chen Wei', [5, 1], 'NOW_SHOWING',
                'When a research station loses contact with Earth, a small crew must repair it while something unknown drifts closer.'],
            [4, 'The Quiet House', 98, -7, 'English', 'R', 'Oliver Grant', 'Lena Ford, Mason Cole, Ruth Abbott', [4, 8], 'NOW_SHOWING',
                'A family moves into a remote house where the silence seems to listen back. Some doors should stay closed.'],
            [5, 'Monsoon Letters', 115, -20, 'Urdu', 'PG', 'Sadia Mirza', 'Fawad Anwar, Mahira Shah, Adeel Chaudhry', [3, 6], 'NOW_SHOWING',
                'Two strangers exchange letters through a faulty post office for a whole monsoon, falling in love without ever meeting.'],
            [6, 'Pixel Pals', 92, -28, 'English', 'G', 'Kim Alvarez', 'Voices: Tara Bloom, Leo Park, Dina Ross', [7, 2], 'NOW_SHOWING',
                'A group of forgotten arcade characters escape their machine and race to find a way back before closing time.'],
            [7, 'Iron Dynasty', 150, 24, 'English', 'PG-13', 'Hiroshi Tanabe', 'Ken Mori, Aiko Sato, Rahul Verma', [1, 3], 'COMING_SOON',
                'An epic tale of rival clans, ancient swords and one heir who must unite a divided kingdom.'],
            [8, 'Last Train Home', 110, 45, 'Urdu', 'PG', 'Ahsan Raza', 'Noman Jaffri, Zara Hashmi', [3], 'COMING_SOON',
                'On the last train of the year, strangers share stories that change their lives forever.'],
            [9, 'Neon Heist', 119, -120, 'English', 'PG-13', 'Vera Castellanos', 'Dante Moore, Yuki Tan, Omar Haddad', [1, 8], 'ARCHIVED',
                'A crew of specialists plans an impossible robbery in a city made of light.'],
        ];

        foreach ($movies as [$id, $title, $minutes, $offset, $language, $rating, $director, $cast, $genreIds, $status, $synopsis]) {
            DB::insert(
                "INSERT INTO movie (movie_id, title, duration_minutes, release_date, language, content_rating, director,
                                    cast_members, synopsis, poster_url, trailer_url, movie_status, created_at)
                 VALUES (?, ?, ?, DATE_ADD(CURDATE(), INTERVAL ? DAY), ?, ?, ?, ?, ?, NULL, ?, ?,
                         DATE_ADD(CURDATE(), INTERVAL ? DAY))
                 ON DUPLICATE KEY UPDATE title = VALUES(title), duration_minutes = VALUES(duration_minutes),
                    language = VALUES(language), content_rating = VALUES(content_rating), director = VALUES(director),
                    cast_members = VALUES(cast_members), synopsis = VALUES(synopsis), movie_status = VALUES(movie_status)",
                [$id, $title, $minutes, $offset, $language, $rating, $director, $cast, $synopsis,
                    "https://trailers.qissa.pk/watch/$id", $status, $offset - 20]
            );
            foreach ($genreIds as $genreId) {
                DB::insert('INSERT IGNORE INTO movie_genre (movie_id, genre_id) VALUES (?, ?)', [$id, $genreId]);
            }
        }

        // movie, user, rating, text   (one review per customer per movie)
        $reviews = [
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
            [4, 5, 4, "Properly creepy. Don't watch alone."],
        ];
        foreach ($reviews as $i => [$movieId, $userId, $rating, $text]) {
            DB::insert(
                'INSERT INTO movie_review (movie_id, user_id, rating, review_text, created_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(DATE_ADD(CURDATE(), INTERVAL ? DAY), INTERVAL 20 HOUR))
                 ON DUPLICATE KEY UPDATE rating = VALUES(rating), review_text = VALUES(review_text)',
                [$movieId, $userId, $rating, $text, -(18 - $i)]
            );
        }
    }
}
