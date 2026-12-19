<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Тестовые запросы Symfony по умолчанию идут с «Accept-Language: en-us,en;q=0.5» — как от английского браузера.
        // Убираем: без заголовка язык страницы — APP_LOCALE (в phpunit.xml — ru). Тест может задать свой заголовок.
        $this->withServerVariables(['HTTP_ACCEPT_LANGUAGE' => '']);
    }
}
