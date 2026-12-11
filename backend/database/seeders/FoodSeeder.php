<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Food menu (ids match the front-end demo data). Needed by food pre-orders in the Booking module.
 * Existing items are left untouched, so re-seeding never undoes admin edits (an icon is only filled in when empty).
 */
class FoodSeeder extends Seeder
{
    public function run(): void
    {
        // id, name, category, description, price, availability, emoji
        $items = [
            [1, 'Salted Popcorn (Large)', 'SNACKS', 'Freshly popped, lightly salted', 650, 'AVAILABLE', '🍿'],
            [2, 'Caramel Popcorn', 'SNACKS', 'Sweet caramel-coated popcorn', 750, 'AVAILABLE', '🍯'],
            [3, 'Nachos with Cheese', 'SNACKS', 'Crispy nachos with warm cheese dip', 600, 'AVAILABLE', '🧀'],
            [4, 'French Fries', 'SNACKS', 'Golden fries with ketchup', 400, 'AVAILABLE', '🍟'],
            [5, 'Chicken Burger', 'MEALS', 'Grilled chicken patty, lettuce and house sauce', 700, 'AVAILABLE', '🍔'],
            [6, 'Chicken Wrap', 'MEALS', 'Tortilla wrap with grilled chicken and veggies', 650, 'AVAILABLE', '🌯'],
            [7, 'Soft Drink (500ml)', 'DRINKS', 'Chilled cola, lemon-lime or orange', 250, 'AVAILABLE', '🥤'],
            [8, 'Iced Coffee', 'DRINKS', 'Cold brew with milk and ice', 450, 'AVAILABLE', '☕'],
            [9, 'Mineral Water', 'DRINKS', 'Still water, 500ml', 120, 'AVAILABLE', '💧'],
            [10, 'Chocolate Brownie', 'DESSERTS', 'Warm fudge brownie', 380, 'UNAVAILABLE', '🍫'],
            [11, 'Ice Cream Cup', 'DESSERTS', 'Two scoops with toppings', 300, 'AVAILABLE', '🍨'],
            [12, 'Popcorn + 2 Drinks Combo', 'COMBOS', 'Large popcorn with two soft drinks', 1050, 'AVAILABLE', '🎬'],
        ];
        foreach ($items as [$id, $name, $category, $description, $price, $availability, $emoji]) {
            DB::insert(
                'INSERT IGNORE INTO food_item (food_item_id, item_name, category, description, emoji, current_price, availability_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $name, $category, $description, $emoji, $price, $availability]
            );
            DB::update('UPDATE food_item SET emoji = ? WHERE food_item_id = ? AND emoji IS NULL', [$emoji, $id]);
        }
    }
}
