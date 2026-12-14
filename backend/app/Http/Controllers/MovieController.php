<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsAudit;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 2 - Movie catalogue.
 * Tables used: genre, movie, movie_genre, movie_review (+ user_account for the reviewer name, audit_log for the trail).
 *
 *  Public ........ GET    /api/catalogue
 *  Customers ..... POST   /api/movies/{id}/reviews
 *  Admin/Manager . POST   /api/movies          PUT /api/movies/{id}          DELETE /api/movies/{id}
 *                  POST   /api/genres          DELETE /api/genres/{id}       DELETE /api/reviews/{id}
 */
class MovieController extends Controller
{
    use LogsAudit;

    private const RATINGS = ['G', 'PG', 'PG-13', 'R'];
    private const STATUSES = ['COMING_SOON', 'NOW_SHOWING', 'ARCHIVED'];

    /* ------------------------------------------------------------- GET /api/catalogue */
    /** Everything the public pages need in one round trip: genres, movies, their genre links and the reviews. */
    public function catalogue(): JsonResponse
    {
        $genres = DB::select('SELECT genre_id, genre_name FROM genre ORDER BY genre_name');

        $movies = DB::select(
            'SELECT movie_id, title, duration_minutes, release_date, language, content_rating, director,
                    cast_members, synopsis, poster_url, trailer_url, movie_status, created_at
               FROM movie
              ORDER BY release_date DESC, movie_id DESC'
        );

        $links = DB::select('SELECT movie_id, genre_id FROM movie_genre ORDER BY movie_id, genre_id');

        $reviews = DB::select(
            'SELECT r.review_id, r.movie_id, r.user_id, u.full_name AS reviewer_name,
                    r.rating, r.review_text, r.created_at
               FROM movie_review r
               JOIN user_account u ON u.user_id = r.user_id
              ORDER BY r.created_at DESC, r.review_id DESC'
        );

        return response()->json([
            'genres' => $genres,
            'movies' => $movies,
            'movie_genres' => $links,
            'reviews' => $reviews,
        ]);
    }

    /* ----------------------------------------------------------------- POST /api/movies */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateMovie($request);
        $genreIds = $this->checkGenres($data['genre_ids'] ?? []);
        if ($genreIds === null) {
            return $this->fieldError('genre_ids', 'One of the chosen genres does not exist.');
        }

        $posterUrl = $this->storePoster($request);

        DB::beginTransaction();
        try {
            DB::insert(
                'INSERT INTO movie (title, duration_minutes, release_date, language, content_rating, director,
                                    cast_members, synopsis, poster_url, trailer_url, movie_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                $this->movieParams($data, $posterUrl)
            );
            $id = (int) DB::getPdo()->lastInsertId();
            $this->saveGenres($id, $genreIds);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteStoredPoster($posterUrl);
            throw $e;
        }

        $created = $this->findMovie($id);
        $this->audit($request, $this->actorId($request), 'CREATE', 'movie', $id, null, $this->auditView($created, $genreIds));

        return response()->json(['movie' => $created, 'genre_ids' => $genreIds], 201);
    }

    /* ------------------------------------------------------------------ PUT /api/movies/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $before = $this->findMovie($id);
        if (! $before) {
            return response()->json(['message' => 'Movie not found.'], 404);
        }
        $beforeGenres = $this->genreIdsOf($id);

        $data = $this->validateMovie($request);
        $genreIds = $this->checkGenres($data['genre_ids'] ?? []);
        if ($genreIds === null) {
            return $this->fieldError('genre_ids', 'One of the chosen genres does not exist.');
        }

        $removePoster = $request->boolean('remove_poster');
        $newPosterUrl = $request->hasFile('poster') ? $this->storePoster($request) : null;
        $posterUrl = $newPosterUrl ?? ($removePoster ? null : $before->poster_url);

        DB::beginTransaction();
        try {
            DB::update(
                'UPDATE movie
                    SET title = ?, duration_minutes = ?, release_date = ?, language = ?, content_rating = ?, director = ?,
                        cast_members = ?, synopsis = ?, poster_url = ?, trailer_url = ?, movie_status = ?
                  WHERE movie_id = ?',
                [...$this->movieParams($data, $posterUrl), $id]
            );
            $this->saveGenres($id, $genreIds);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteStoredPoster($newPosterUrl);
            throw $e;
        }

        if ($newPosterUrl !== null || $removePoster) {
            $this->deleteStoredPoster($before->poster_url);
        }

        $after = $this->findMovie($id);
        $this->audit(
            $request, $this->actorId($request), 'UPDATE', 'movie', $id,
            $this->auditView($before, $beforeGenres), $this->auditView($after, $genreIds)
        );

        return response()->json(['movie' => $after, 'genre_ids' => $genreIds]);
    }

    /* --------------------------------------------------------------- DELETE /api/movies/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $movie = $this->findMovie($id);
        if (! $movie) {
            return response()->json(['message' => 'Movie not found.'], 404);
        }
        $genreIds = $this->genreIdsOf($id);

        try {
            // movie_genre and movie_review rows are removed by ON DELETE CASCADE.
            DB::delete('DELETE FROM movie WHERE movie_id = ?', [$id]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // showtime.movie_id still points here
                return response()->json(['message' => 'This movie already has showtimes and cannot be deleted. Archive it instead.'], 409);
            }
            throw $e;
        }
        $this->deleteStoredPoster($movie->poster_url);
        $this->audit($request, $this->actorId($request), 'DELETE', 'movie', $id, $this->auditView($movie, $genreIds), null);

        return response()->json(['message' => 'Movie deleted.']);
    }

    /* ----------------------------------------------------------------- POST /api/genres */
    public function storeGenre(Request $request): JsonResponse
    {
        $data = $request->validate(['genre_name' => ['required', 'string', 'min:2', 'max:50']]);
        $name = trim($data['genre_name']);

        if (DB::selectOne('SELECT genre_id FROM genre WHERE LOWER(genre_name) = LOWER(?)', [$name])) {
            return $this->fieldError('genre_name', 'That genre already exists.');
        }
        DB::insert('INSERT INTO genre (genre_name) VALUES (?)', [$name]);
        $id = (int) DB::getPdo()->lastInsertId();

        $this->audit($request, $this->actorId($request), 'CREATE', 'genre', $id, null, ['genre_name' => $name]);

        return response()->json(['genre' => ['genre_id' => $id, 'genre_name' => $name]], 201);
    }

    /* --------------------------------------------------------------- DELETE /api/genres/{id} */
    public function destroyGenre(Request $request, int $id): JsonResponse
    {
        $genre = DB::selectOne('SELECT genre_id, genre_name FROM genre WHERE genre_id = ?', [$id]);
        if (! $genre) {
            return response()->json(['message' => 'Genre not found.'], 404);
        }

        try {
            DB::delete('DELETE FROM genre WHERE genre_id = ?', [$id]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // movie_genre still uses it
                return response()->json(['message' => 'This genre is used by movies and cannot be deleted.'], 409);
            }
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'DELETE', 'genre', $id, ['genre_name' => $genre->genre_name], null);

        return response()->json(['message' => 'Genre deleted.']);
    }

    /* ------------------------------------------------------ POST /api/movies/{id}/reviews */
    public function storeReview(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        if (! $this->findMovie($id)) {
            return response()->json(['message' => 'Movie not found.'], 404);
        }

        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'review_text' => ['nullable', 'string', 'max:1000'],
        ]);

        // One review per customer per movie (also enforced by the unique key uq_review_once).
        if (DB::selectOne('SELECT review_id FROM movie_review WHERE movie_id = ? AND user_id = ?', [$id, $me->user_id])) {
            return response()->json(['message' => 'You have already reviewed this movie.'], 409);
        }

        // Only customers who hold a confirmed booking for this movie may review it.
        $watched = DB::selectOne(
            "SELECT b.booking_id FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id
              WHERE b.user_id = ? AND b.booking_status = 'CONFIRMED' AND s.movie_id = ? LIMIT 1",
            [$me->user_id, $id]
        );
        if (! $watched) {
            return response()->json(['message' => 'Only customers with a confirmed booking for this movie can review it.'], 403);
        }

        $text = isset($data['review_text']) ? trim($data['review_text']) : '';
        DB::insert(
            'INSERT INTO movie_review (movie_id, user_id, rating, review_text) VALUES (?, ?, ?, ?)',
            [$id, $me->user_id, (int) $data['rating'], $text !== '' ? $text : null]
        );
        $reviewId = (int) DB::getPdo()->lastInsertId();

        $review = DB::selectOne(
            'SELECT r.review_id, r.movie_id, r.user_id, u.full_name AS reviewer_name, r.rating, r.review_text, r.created_at
               FROM movie_review r JOIN user_account u ON u.user_id = r.user_id
              WHERE r.review_id = ?',
            [$reviewId]
        );

        return response()->json(['review' => $review], 201);
    }

    /* -------------------------------------------------------------- DELETE /api/reviews/{id} */
    public function destroyReview(Request $request, int $id): JsonResponse
    {
        $review = DB::selectOne('SELECT review_id, movie_id, user_id, rating, review_text FROM movie_review WHERE review_id = ?', [$id]);
        if (! $review) {
            return response()->json(['message' => 'Review not found.'], 404);
        }
        DB::delete('DELETE FROM movie_review WHERE review_id = ?', [$id]);
        $this->audit($request, $this->actorId($request), 'DELETE', 'movie_review', $id, (array) $review, null);

        return response()->json(['message' => 'Review removed.']);
    }

    /* ------------------------------------------------------------------------- helpers */

    private function actorId(Request $request): int
    {
        return $request->attributes->get('auth_user')->user_id;
    }

    private function validateMovie(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:200'],
            'duration_minutes' => ['required', 'integer', 'between:20,400'],
            'release_date' => ['required', 'date_format:Y-m-d'],
            'language' => ['required', 'string', 'max:30'],
            'content_rating' => ['required', Rule::in(self::RATINGS)],
            'director' => ['nullable', 'string', 'max:120'],
            'cast_members' => ['nullable', 'string', 'max:500'],
            'synopsis' => ['nullable', 'string', 'max:5000'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'poster_url' => ['prohibited'],
            'remove_poster' => ['nullable', 'boolean'],
            'trailer_url' => ['nullable', 'url', 'max:500'],
            'movie_status' => ['required', Rule::in(self::STATUSES)],
            'genre_ids' => ['nullable', 'array'],
            'genre_ids.*' => ['integer'],
        ], [
            'poster.image' => 'Please upload a valid image file (JPG, PNG, WEBP, or GIF).',
            'poster.mimes' => 'Please upload a valid image file (JPG, PNG, WEBP, or GIF).',
            'poster_url.prohibited' => 'Upload a movie poster image file instead of a URL.',
        ]);
    }

    /** Values for the INSERT / UPDATE column list, in order (empty strings become NULL). */
    private function movieParams(array $d, ?string $posterUrl): array
    {
        $blank = fn ($v) => (isset($v) && trim((string) $v) !== '') ? trim((string) $v) : null;

        return [
            trim($d['title']), (int) $d['duration_minutes'], $d['release_date'], trim($d['language']), $d['content_rating'],
            $blank($d['director'] ?? null), $blank($d['cast_members'] ?? null), $blank($d['synopsis'] ?? null),
            $posterUrl, $blank($d['trailer_url'] ?? null), $d['movie_status'],
        ];
    }

    private function storePoster(Request $request): ?string
    {
        if (! $request->hasFile('poster')) {
            return null;
        }
        $file = $request->file('poster');
        $dir = public_path('uploads/posters');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $ext = $file->extension() ?: 'jpg';
        $filename = 'poster_'.bin2hex(random_bytes(12)).'.'.$ext;
        $file->move($dir, $filename);

        return $request->getSchemeAndHttpHost().'/uploads/posters/'.$filename;
    }

    private function deleteStoredPoster(?string $url): void
    {
        if (! $url) {
            return;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/uploads/posters/')) {
            return;
        }
        $filename = basename($path);
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
            return;
        }
        $fullPath = public_path('uploads/posters/'.$filename);
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function findMovie(int $id): ?object
    {
        return DB::selectOne(
            'SELECT movie_id, title, duration_minutes, release_date, language, content_rating, director,
                    cast_members, synopsis, poster_url, trailer_url, movie_status, created_at
               FROM movie WHERE movie_id = ?',
            [$id]
        );
    }

    /** @return int[] */
    private function genreIdsOf(int $movieId): array
    {
        return array_map(
            fn ($r) => (int) $r->genre_id,
            DB::select('SELECT genre_id FROM movie_genre WHERE movie_id = ? ORDER BY genre_id', [$movieId])
        );
    }

    /** Unique ids that all exist in genre, or null when one is unknown. @return int[]|null */
    private function checkGenres(array $ids): ?array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if (! $ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $found = DB::selectOne("SELECT COUNT(*) AS n FROM genre WHERE genre_id IN ($marks)", $ids);

        return (int) $found->n === count($ids) ? $ids : null;
    }

    /** Replace the movie_genre rows of one movie (call inside a transaction). */
    private function saveGenres(int $movieId, array $genreIds): void
    {
        DB::delete('DELETE FROM movie_genre WHERE movie_id = ?', [$movieId]);
        foreach ($genreIds as $genreId) {
            DB::insert('INSERT INTO movie_genre (movie_id, genre_id) VALUES (?, ?)', [$movieId, $genreId]);
        }
    }

    private function auditView(object $m, array $genreIds): array
    {
        return [
            'title' => $m->title, 'duration_minutes' => $m->duration_minutes, 'release_date' => $m->release_date,
            'language' => $m->language, 'content_rating' => $m->content_rating, 'movie_status' => $m->movie_status,
            'genre_ids' => $genreIds,
        ];
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
