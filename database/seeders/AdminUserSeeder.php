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
        $admin = User::firstOrCreate(
            ['email' => 'admin@pay.com'],
            [
                'name' => 'Admin',
                'password' => Hash::make('password'),
            ]
        );

        // The seeded admin owns its mailbox by definition — pre-verify so
        // installs never see a login block on an account they can't verify.
        if ($admin->email_verified_at === null) {
            $admin->forceFill([
                'email_verified_at' => now(),
                'email_verification_required' => false,
            ])->save();
        }
    }
}
