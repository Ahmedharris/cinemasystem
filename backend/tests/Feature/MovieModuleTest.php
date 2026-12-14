<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 2 (movie catalogue). Needs the seeded data (php artisan db:seed).
 * DatabaseTransactions rolls back everything a test writes.
 */
class MovieModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function token(string $email, string $password = 'demo1234'): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/auth/login', compact('email', 'password'))->assertOk()->json('token');
    }

    private function as(string $token): static
    {
        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    private function movieBody(array $over = []): array
    {
        return array_merge([
            'title' => 'Test Feature', 'duration_minutes' => 101, 'release_date' => '2030-01-15', 'language' => 'English',
            'content_rating' => 'PG', 'director' => 'T. Director', 'cast_members' => 'A, B', 'synopsis' => 'A test movie.',
            'trailer_url' => 'https://example.com/trailer', 'movie_status' => 'COMING_SOON', 'genre_ids' => [1, 2],
        ], $over);
    }

    public function test_catalogue_is_public_and_contains_movies_genres_and_reviews(): void
    {
        $res = $this->getJson('/api/catalogue')->assertOk();
        $this->assertGreaterThanOrEqual(9, count($res->json('movies')));
        $this->assertGreaterThanOrEqual(8, count($res->json('genres')));
        $this->assertNotEmpty($res->json('movie_genres'));
        $this->assertNotEmpty($res->json('reviews'));
        $this->assertArrayHasKey('reviewer_name', $res->json('reviews.0'));
        $this->assertArrayNotHasKey('email', $res->json('reviews.0')); // no private data
    }

    public function test_admin_can_create_update_and_delete_a_movie_with_genres_and_audit(): void
    {
        $admin = $this->token('admin@qissa.pk');

        $res = $this->as($admin)->postJson('/api/movies', $this->movieBody())->assertCreated();
        $id = $res->json('movie.movie_id');
        $this->assertSame([1, 2], $res->json('genre_ids'));
        $this->assertSame(2, DB::selectOne('SELECT COUNT(*) n FROM movie_genre WHERE movie_id = ?', [$id])->n);
        $this->assertSame(1, DB::selectOne("SELECT COUNT(*) n FROM audit_log WHERE action='CREATE' AND entity_name='movie' AND entity_id = ?", [(string) $id])->n);

        $this->as($admin)->putJson("/api/movies/$id", $this->movieBody(['title' => 'Renamed', 'movie_status' => 'NOW_SHOWING', 'genre_ids' => [3]]))
            ->assertOk()->assertJsonPath('movie.title', 'Renamed');
        $this->assertSame([3], array_map(fn ($r) => (int) $r->genre_id, DB::select('SELECT genre_id FROM movie_genre WHERE movie_id = ?', [$id])));
        $this->assertSame(1, DB::selectOne("SELECT COUNT(*) n FROM audit_log WHERE action='UPDATE' AND entity_name='movie' AND entity_id = ?", [(string) $id])->n);

        $this->as($admin)->deleteJson("/api/movies/$id")->assertOk();
        $this->assertNull(DB::selectOne('SELECT movie_id FROM movie WHERE movie_id = ?', [$id]));
        $this->assertSame(0, DB::selectOne('SELECT COUNT(*) n FROM movie_genre WHERE movie_id = ?', [$id])->n); // cascade
    }

    public function test_movie_validation_and_permissions(): void
    {
        $admin = $this->token('admin@qissa.pk');
        $this->as($admin)->postJson('/api/movies', $this->movieBody(['title' => '', 'duration_minutes' => 5, 'content_rating' => 'X']))
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'duration_minutes', 'content_rating']);
        $this->as($admin)->postJson('/api/movies', $this->movieBody(['poster_url' => 'https://example.com/poster.jpg']))
            ->assertStatus(422)->assertJsonValidationErrors(['poster_url']);
        $this->as($admin)->post('/api/movies', $this->movieBody(['poster' => UploadedFile::fake()->create('not-image.pdf', 10, 'application/pdf')]))
            ->assertStatus(422)->assertJsonValidationErrors(['poster']);
        $this->as($admin)->postJson('/api/movies', $this->movieBody(['genre_ids' => [9999]]))
            ->assertStatus(422)->assertJsonPath('errors.genre_ids.0', 'One of the chosen genres does not exist.');
        $this->as($admin)->putJson('/api/movies/999999', $this->movieBody())->assertStatus(404);

        // box office staff and anonymous visitors cannot change the catalogue
        $this->as($this->token('boxoffice.lahore@qissa.pk'))->postJson('/api/movies', $this->movieBody())->assertStatus(403);
        $this->flushHeaders()->postJson('/api/movies', $this->movieBody())->assertStatus(401);
        // managers can
        $this->as($this->token('manager.lahore@qissa.pk'))->postJson('/api/movies', $this->movieBody(['title' => 'By Manager']))->assertCreated();
    }

    public function test_genres_can_be_added_but_not_duplicated_or_deleted_while_in_use(): void
    {
        $admin = $this->token('admin@qissa.pk');
        $id = $this->as($admin)->postJson('/api/genres', ['genre_name' => 'Documentary'])->assertCreated()->json('genre.genre_id');
        $this->as($admin)->postJson('/api/genres', ['genre_name' => 'documentary'])->assertStatus(422);
        $this->as($admin)->deleteJson("/api/genres/$id")->assertOk();
        $this->as($admin)->deleteJson('/api/genres/1')->assertStatus(409); // Action is used by seeded movies
    }

    public function test_customer_can_review_once_and_staff_can_remove_the_review(): void
    {
        $this->postJson('/api/auth/register', ['full_name' => 'Review Tester', 'email' => 'review.tester@example.com', 'password' => 'secret1'])->assertCreated();
        $customer = $this->token('review.tester@example.com', 'secret1');

        // without a confirmed booking for the movie there is no review
        $this->as($customer)->postJson('/api/movies/6/reviews', ['rating' => 4])->assertStatus(403);
        $userId = (int) DB::selectOne('SELECT user_id FROM user_account WHERE email = ?', ['review.tester@example.com'])->user_id;
        $show = DB::selectOne('SELECT showtime_id FROM showtime WHERE movie_id = 6 ORDER BY showtime_id LIMIT 1');
        $this->assertNotNull($show, 'the seeded timetable has a show of movie 6');
        DB::insert(
            "INSERT INTO booking (booking_reference, user_id, showtime_id, booking_channel, booking_status, booking_time)
             VALUES ('CMREVIEW1', ?, ?, 'WEB', 'PENDING', NOW())",
            [$userId, $show->showtime_id]
        );
        $this->as($customer)->postJson('/api/movies/6/reviews', ['rating' => 4])->assertStatus(403); // pending is not enough
        DB::update("UPDATE booking SET booking_status = 'CONFIRMED' WHERE booking_reference = 'CMREVIEW1'");

        $res = $this->as($customer)->postJson('/api/movies/6/reviews', ['rating' => 4, 'review_text' => '  Nice  '])->assertCreated();
        $this->assertSame('Review Tester', $res->json('review.reviewer_name'));
        $this->assertSame('Nice', $res->json('review.review_text'));
        $reviewId = $res->json('review.review_id');

        $this->as($customer)->postJson('/api/movies/6/reviews', ['rating' => 5])->assertStatus(409);
        $this->as($customer)->postJson('/api/movies/1/reviews', ['rating' => 9])->assertStatus(422);
        $this->as($customer)->postJson('/api/movies/999999/reviews', ['rating' => 5])->assertStatus(404);
        $this->as($customer)->deleteJson("/api/reviews/$reviewId")->assertStatus(403); // customers cannot moderate
        $this->as($this->token('admin@qissa.pk'))->postJson('/api/movies/1/reviews', ['rating' => 5])->assertStatus(403); // staff do not review

        $this->as($this->token('manager.lahore@qissa.pk'))->deleteJson("/api/reviews/$reviewId")->assertOk();
        $this->assertNull(DB::selectOne('SELECT review_id FROM movie_review WHERE review_id = ?', [$reviewId]));
    }
}
