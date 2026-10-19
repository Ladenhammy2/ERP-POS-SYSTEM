<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        // firstOrCreate (not updateOrCreate): re-running seeders must never
        // reset a rotated production password back to a seeded one.
        User::firstOrCreate(
            ['email' => 'admin@pay.com'],
            [
                'name' => 'Admin',
                'password' => Hash::make('password'),
            ]
        );
    }
}
