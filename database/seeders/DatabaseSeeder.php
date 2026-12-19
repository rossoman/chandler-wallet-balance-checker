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
            $this->command->warn('ADMIN_EMAIL / ADMIN_PASSWORD не заданы в .env — админ не создан.');

            return;
        }

        User::updateOrCreate(['email' => $email], ['name' => 'Admin', 'password' => $password]);
        $this->command->info("Админ {$email} готов.");
    }
}
