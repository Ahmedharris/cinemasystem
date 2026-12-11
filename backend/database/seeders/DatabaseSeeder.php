<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * The database structure comes from ../database/schema.sql (see the ERD).
     * Each module adds its seeder here:  php artisan db:seed
     */
    public function run(): void
    {
        $this->call([
            UsersSeeder::class, // Module 1 - cinemas + demo accounts
            MoviesSeeder::class, // Module 2 - genres, movies, reviews
            VenuesSeeder::class, // Module 3 - seat categories, screens, seats
            ShowtimesSeeder::class, // Module 4 - the daily timetable and its prices
            PromotionsSeeder::class, // Module 5 - promo codes
            FoodSeeder::class, // food menu (used by food pre-orders)
            HistorySeeder::class, // Module 9 - a month of sample sales for the dashboard and reports (demo data, runs once)
        ]);
    }
}
