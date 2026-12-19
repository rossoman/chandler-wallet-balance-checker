<?php

namespace Tests\Feature;

use App\Http\Controllers\Cabinet\CabinetController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\SetLocale;
use App\Models\ApiKey;
use App\Models\TelegramChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Два языка сайта, кабинета и бота: английский по умолчанию, русский — по выбору посетителя. */
class LocaleTest extends TestCase
{
    use RefreshDatabase;

    private const CYRILLIC = '/[А-Яа-яЁё]/u';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.locale' => 'en']); // как в бою; phpunit.xml ставит ru ради остальных тестов
        config(['services.telegram' => ['token' => '1:test', 'username' => 'wc_test_bot', 'webhook_secret' => 'hook-secret']]);
    }

    /** @return array{0: ApiKey, 1: string} */
    private function invited(?int $trialDays = 30): array
    {
        $key = new ApiKey(['name' => 'Acme Ltd', 'active' => true, 'trial_days' => $trialDays]);
        $key->issueSecret();
        $token = basename(parse_url($key->issueInvite(), PHP_URL_PATH));
        $key->save();

        return [$key, $token];
    }

    /** Заголовки страницы: <title>, og:title, h1, h2 — одной строкой. */
    private function headings(string $html): string
    {
        preg_match_all('~<title>.*?</title>|<h[1-3][^>]*>.*?</h[1-3]>|property="og:(?:title|description)" content="[^"]*"~su', $html, $m);

        return implode("\n", $m[0]);
    }

    private function hook(string $text, array $from = [], array $chat = ['id' => 555, 'type' => 'private', 'username' => 'ivan'])
    {
        return $this->postJson('/telegram/webhook', [
            'update_id' => 1,
            'message' => ['message_id' => 1, 'chat' => $chat, 'text' => $text] + ($from ? ['from' => $from] : []),
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret']);
    }

    private function linkCode(string $query = ''): string
    {
        $r = $this->post('/cabinet/telegram'.$query)->assertRedirect();

        return substr($r->headers->get('Location'), -32);
    }

    public function test_english_is_the_default(): void
    {
        $html = $this->get('/')->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Check a wallet')
            ->assertSee('og:locale" content="en_US"', false)
            ->assertSee('API documentation')
            ->getContent();
        $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, $this->headings($html));
        // Кириллица на английской странице — только название языка в переключателе.
        $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, str_replace('Русский', '', $html));
    }

    public function test_lang_parameter_switches_pages_to_english(): void
    {
        config(['app.locale' => 'ru']);
        [, $token] = $this->invited();

        $home = $this->get('/?lang=en')->assertOk()->assertSee('<html lang="en">', false)->assertSee('Check a wallet')->getContent();
        $docs = $this->get('/docs?lang=en')->assertOk()->assertSee('API key')->assertSee('only addresses with a balance')
            ->assertSee('Submit addresses and collect the result later')->getContent();
        $invite = $this->get("/invite/{$token}?lang=en")->assertOk()
            ->assertSee('property="og:title" content="Your Wallet Checker invitation"', false)
            ->assertSee('30 days free.')
            ->assertSee('Your 30-day trial starts the first time you sign in.')
            ->getContent();
        $invalid = $this->get('/invite/'.str_repeat('a', 48).'?lang=en')->assertNotFound()->assertSee('This link is no longer valid')->getContent();

        foreach ([$home, $docs, $invite, $invalid] as $html) {
            $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, $this->headings($html));
            $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, str_replace('Русский', '', $html));
        }
    }

    public function test_lang_parameter_switches_pages_to_russian(): void
    {
        [, $token] = $this->invited();

        $this->get('/?lang=ru')->assertOk()->assertSee('<html lang="ru">', false)->assertSee('Проверка кошелька')
            ->assertSee('og:locale" content="ru_RU"', false)->assertDontSee('Check a wallet');
        $this->get('/docs?lang=ru')->assertOk()->assertSee('<b>только адреса с балансом</b>', false)->assertSee('wc_ваш_ключ')
            ->assertDontSee('Submit and collect later');
        $this->get("/invite/{$token}?lang=ru")->assertOk()
            ->assertSee('property="og:title" content="Приглашение в Wallet Checker"', false)
            ->assertSee('30 дней бесплатно.');
        // Неизвестный язык не принимается.
        $this->get('/?lang=de')->assertOk()->assertSee('<html lang="en">', false)->assertCookieMissing(SetLocale::COOKIE);
    }

    public function test_choice_is_remembered_in_cookie(): void
    {
        $this->get('/?lang=ru')->assertOk()->assertPlainCookie(SetLocale::COOKIE, 'ru');

        // Следующие страницы — уже без параметра.
        $this->withUnencryptedCookie(SetLocale::COOKIE, 'ru')->get('/docs')->assertOk()
            ->assertSee('<html lang="ru">', false)->assertSee('Отправить адреса и не ждать ответа');
        // Параметр важнее куки, кука — важнее заголовка браузера.
        $this->withUnencryptedCookie(SetLocale::COOKIE, 'ru')->get('/?lang=en')->assertSee('<html lang="en">', false)
            ->assertPlainCookie(SetLocale::COOKIE, 'en');
        $this->withUnencryptedCookie(SetLocale::COOKIE, 'en')->get('/', ['Accept-Language' => 'ru'])->assertSee('<html lang="en">', false);
        // Мусор в куке — язык по умолчанию.
        $this->withUnencryptedCookie(SetLocale::COOKIE, 'xx')->get('/')->assertSee('<html lang="en">', false);
    }

    public function test_accept_language(): void
    {
        $this->get('/', ['Accept-Language' => 'ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7'])->assertSee('<html lang="ru">', false)->assertSee('Проверка кошелька');
        $this->get('/', ['Accept-Language' => 'ru'])->assertSee('<html lang="ru">', false);
        $this->get('/', ['Accept-Language' => 'en-GB,en;q=0.9,ru;q=0.5'])->assertSee('<html lang="en">', false);
        $this->get('/', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertSee('<html lang="en">', false);
        $this->get('/', ['Accept-Language' => 'de,ru;q=0.5'])->assertSee('<html lang="ru">', false);

        // Язык из заголовка в куку не пишется; без заголовка — язык приложения.
        $this->get('/', ['Accept-Language' => 'ru'])->assertCookieMissing(SetLocale::COOKIE);
        config(['app.locale' => 'ru']);
        $this->get('/')->assertSee('<html lang="ru">', false);
        $this->get('/', ['Accept-Language' => 'en-US,en;q=0.9'])->assertSee('<html lang="en">', false);
        $this->get('/', ['Accept-Language' => 'fr'])->assertSee('<html lang="ru">', false);
    }

    public function test_switcher_links_keep_the_page_and_its_query(): void
    {
        $this->get('/docs')->assertOk()
            ->assertSee('href="'.e(url('/docs').'?lang=ru').'"', false)
            ->assertSee('hreflang="en" href="'.e(url('/docs').'?lang=en').'"', false)
            ->assertSee('<b lang="en">English</b>', false);

        Http::fake(['*' => Http::response(['address' => 'garbage', 'valid' => false, 'network' => null])]);
        config(['checker.go_url' => 'http://go.test']);
        $this->get('/?address=garbage&lang=ru')->assertOk()->assertSee('Невалидный адрес')
            ->assertSee('href="'.e(url('/').'?address=garbage&lang=en').'"', false);
    }

    public function test_cabinet_in_english_and_russian(): void
    {
        [, $token] = $this->invited();
        $this->post("/invite/{$token}")->assertRedirect('/cabinet');

        TelegramChat::create(['api_key_id' => ApiKey::sole()->id, 'chat_id' => 7, 'notify' => 'all']);

        $html = $this->get('/cabinet')->assertOk()
            ->assertSee('Dashboard')->assertSee('Chat 7')->assertSee('After every finished check')->assertSee('Trial until')->assertSee('30 days left')
            ->assertSee('Telegram notifications')->assertSee('Connect another chat')
            ->assertSee('Only when addresses with a balance are found', false)
            ->assertSee('Up to 10,000 addresses at a time')
            ->assertSee('Use a .txt, .csv or .gz file.')   // строки для скрипта загрузки
            ->assertSee('en-US')
            ->getContent();
        $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, str_replace('Русский', '', $html));

        $this->post('/cabinet/check', ['addresses' => ''])->assertOk()->assertSee('Paste at least one address.')
            ->assertSee('href="'.e(url('/cabinet').'?lang=ru').'"', false); // со страницы-ответа на POST — на GET кабинета
        $this->postJson('/cabinet/jobs', ['filename' => 'a.exe', 'size' => 10])->assertStatus(422)
            ->assertJsonPath('errors.filename.0', 'Use a .txt, .csv or .gz file.');

        $this->get('/cabinet?lang=ru')->assertOk()
            ->assertSee('Кабинет')->assertSee('Пробный период до')->assertSee('осталось 30 дней')
            ->assertSee('До 10 000 адресов за раз')->assertSee('Только когда нашлись адреса с балансом')
            ->assertSee('ru-RU')->assertDontSee('Telegram notifications');
        $this->withCredentials()->withUnencryptedCookie(SetLocale::COOKIE, 'ru')->postJson('/cabinet/jobs', ['filename' => 'a.exe', 'size' => 10])
            ->assertJsonPath('errors.filename.0', 'Подойдёт файл .txt, .csv или .gz.');

        $this->post('/cabinet/logout');
        $this->withUnencryptedCookie(SetLocale::COOKIE, 'en')->get('/cabinet')->assertRedirect('/')
            ->assertSessionHas('cabinet_error', 'Open the dashboard using your invitation link.');
        $this->get('/')->assertOk()->assertSee('Open the dashboard using your invitation link.');
    }

    public function test_api_messages_are_english_whatever_the_locale(): void
    {
        config(['app.locale' => 'ru']);
        $key = new ApiKey(['name' => 'Trial', 'active' => true, 'trial_days' => 30]);
        $plain = $key->issueSecret();
        $key->save();
        $key->activate();

        $this->postJson('/api/v1/jobs', ['filename' => 'a.exe', 'size' => 10], ['X-API-Key' => $plain, 'Accept-Language' => 'ru'])
            ->assertStatus(422)->assertJsonPath('errors.filename.0', 'Use a .txt, .csv or .gz file.');

        $key->forceFill(['expires_at' => now()->subDay()])->save();
        $this->postJson('/api/v1/jobs', ['filename' => 'a.txt', 'size' => 10], ['X-API-Key' => $plain])
            ->assertStatus(403)->assertJsonPath('message', 'API key has expired.');
    }

    public function test_plural_forms(): void
    {
        $this->assertSame(['1 day', '2 days', '5 days', '21 days'], array_map(fn ($n) => CabinetController::days($n, 'en'), [1, 2, 5, 21]));
        $this->assertSame(['1 день', '3 дня', '11 дней', '21 день'], array_map(fn ($n) => CabinetController::days($n, 'ru'), [1, 3, 11, 21]));
    }

    public function test_telegram_chat_gets_the_cabinet_language(): void
    {
        [, $token] = $this->invited(null);
        $this->post("/invite/{$token}");
        $key = ApiKey::sole();

        // Кабинет на русском → код помнит язык → чат и ответ бота на русском (хотя Telegram у человека английский).
        $code = $this->linkCode('?lang=ru');
        $this->assertSame(['key_id' => $key->id, 'locale' => 'ru'], Cache::get(TelegramWebhookController::linkCacheKey($code)));
        $this->hook("/start {$code}", ['id' => 1, 'language_code' => 'en'])->assertOk()
            ->assertJsonPath('text', fn ($t) => str_contains($t, 'Готово: уведомления по доступу «Acme Ltd»') && str_contains($t, 'Сейчас: только когда нашлись адреса с балансом.'));
        $this->assertSame('ru', TelegramChat::where('chat_id', 555)->value('locale'));
        // Дальше чат отвечает на своём языке.
        $this->hook('hello', ['id' => 1, 'language_code' => 'en'])->assertJsonPath('text', fn ($t) => str_contains($t, 'Подключить Telegram'));

        // Тот же чат подключили заново из английского кабинета — язык меняется.
        $code = $this->linkCode('?lang=en');
        $this->assertSame('en', Cache::get(TelegramWebhookController::linkCacheKey($code))['locale']);
        $this->hook("/start {$code}", ['id' => 1, 'language_code' => 'ru'])
            ->assertJsonPath('text', fn ($t) => str_contains($t, 'Done: notifications for “Acme Ltd” will arrive here.')
                && str_contains($t, 'Current setting: only when addresses with a balance are found.')
                && ! preg_match(self::CYRILLIC, $t));
        $this->assertSame(['en'], TelegramChat::pluck('locale')->all());
        $this->hook('/stop')->assertJsonPath('text', 'Notifications in this chat are turned off.');
    }

    public function test_telegram_replies_to_unlinked_chat_follow_telegram_language(): void
    {
        $this->hook('/start', ['id' => 1, 'language_code' => 'ru'])->assertJsonPath('text', fn ($t) => str_contains($t, 'нажмите «Подключить Telegram»'));
        $this->hook('/start', ['id' => 1, 'language_code' => 'de'])
            ->assertJsonPath('text', fn ($t) => str_contains($t, 'click “Connect Telegram”') && ! preg_match(self::CYRILLIC, $t));
        $this->hook('/stop', ['id' => 1, 'language_code' => 'en-US'])->assertJsonPath('text', 'This chat isn’t subscribed to notifications.');
        $this->hook('/start '.str_repeat('a', 32), ['id' => 1, 'language_code' => 'ru-RU'])->assertJsonPath('text', fn ($t) => str_contains($t, 'Ссылка устарела'));
        // Telegram не прислал язык — язык приложения.
        $this->hook('/stop')->assertJsonPath('text', 'This chat isn’t subscribed to notifications.');
    }

    public function test_link_code_issued_before_languages_still_works(): void
    {
        [, $token] = $this->invited(null);
        $this->post("/invite/{$token}");
        $key = ApiKey::sole();

        $code = str_repeat('b', 32);
        Cache::put(TelegramWebhookController::linkCacheKey($code), $key->id, now()->addMinutes(5)); // старый формат: только id
        $this->hook("/start {$code}", ['id' => 1, 'language_code' => 'ru'])->assertJsonPath('text', fn ($t) => str_contains($t, 'Готово'));
        $this->assertSame('ru', TelegramChat::sole()->locale);
    }

    public function test_every_russian_string_has_a_translation_with_the_same_placeholders(): void
    {
        $ru = json_decode(file_get_contents(lang_path('ru.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($ru as $en => $text) {
            preg_match_all('/:[a-z_]+/', $en, $a);
            preg_match_all('/:[a-z_]+/', $text, $b);
            $this->assertEqualsCanonicalizing(array_unique($a[0]), array_unique($b[0]), $en);
            $this->assertDoesNotMatchRegularExpression(self::CYRILLIC, $en);
        }

        // Все строки, которые просят у переводчика страницы и контроллеры, есть в lang/ru.json.
        $files = array_merge(
            glob(resource_path('views/*.blade.php')), glob(resource_path('views/*/*.blade.php')),
            glob(app_path('Http/Controllers/*.php')), glob(app_path('Http/Controllers/*/*.php')), glob(app_path('Http/Middleware/*.php')),
            glob(app_path('Services/*.php')), glob(app_path('Console/Commands/*.php')), [base_path('routes/console.php')],
        );
        $missing = [];
        foreach ($files as $file) {
            preg_match_all("/(?:__|trans_choice)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/u", file_get_contents($file), $m);
            foreach ($m[1] as $key) {
                $key = stripslashes($key);
                if (! isset($ru[$key])) {
                    $missing[] = basename($file).': '.$key;
                }
            }
        }
        $this->assertSame([], $missing);
        foreach (TelegramChat::MODES as $label) {
            $this->assertArrayHasKey($label, $ru);
        }
    }
}
