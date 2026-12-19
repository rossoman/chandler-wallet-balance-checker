<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Создаёт админа из ADMIN_EMAIL / ADMIN_PASSWORD в .env.
     */
    public function run(): void
    {
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');

        if (! $email || ! $password) {
            $this->command->warn(__('ADMIN_EMAIL / ADMIN_PASSWORD are not set in .env — no admin was created.'));

            return;
        }

        User::updateOrCreate(['email' => $email], ['name' => 'Admin', 'password' => $password]);
        $this->command->info(__('Admin :email is ready.', ['email' => $email]));
    }
}
