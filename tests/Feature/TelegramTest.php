<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\TelegramChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelegramTest extends TestCase
{
    use RefreshDatabase;

    private ApiKey $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram' => ['token' => '1:test', 'username' => 'wc_test_bot', 'webhook_secret' => 'hook-secret']]);

        $key = new ApiKey(['name' => 'Клиент', 'active' => true]);
        $key->issueSecret();
        $token = basename(parse_url($key->issueInvite(), PHP_URL_PATH));
        $key->save();
        $this->post("/invite/{$token}");
        $this->client = $key->fresh();
    }

    private function hook(string $text, array $chat = ['id' => 555, 'type' => 'private', 'username' => 'ivan'], string $secret = 'hook-secret')
    {
        return $this->postJson('/telegram/webhook', ['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => $chat, 'text' => $text]],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    /** Кабинет выдаёт одноразовый код и отправляет в бота. */
    private function linkCode(bool $group = false): string
    {
        $r = $this->post('/cabinet/telegram', $group ? ['group' => '1'] : [])->assertRedirect();
        $this->assertMatchesRegularExpression('~^https://t\.me/wc_test_bot\?'.($group ? 'startgroup' : 'start').'=[A-Za-z0-9]{32}$~', $r->headers->get('Location'));

        return substr($r->headers->get('Location'), -32);
    }

    public function test_subscribe_from_cabinet_and_change_mode(): void
    {
        $this->get('/cabinet')->assertOk()->assertSee('Подключить Telegram');

        $code = $this->linkCode();
        $this->hook("/start {$code}")->assertOk()
            ->assertJson(['method' => 'sendMessage', 'chat_id' => 555])
            ->assertJsonPath('text', fn ($t) => str_contains($t, 'по доступу «Клиент»') && str_contains($t, 'только когда нашлись адреса с балансом'));

        $chat = TelegramChat::sole();
        $this->assertSame([$this->client->id, 555, '@ivan', 'found'], [$chat->api_key_id, $chat->chat_id, $chat->title, $chat->notify]);
        $this->get('/cabinet')->assertSee('@ivan')->assertSee('Подключить ещё чат');

        // Код одноразовый.
        $this->hook("/start {$code}")->assertJsonPath('text', fn ($t) => str_contains($t, 'устарела'));
        $this->assertSame(1, TelegramChat::count());

        $this->patch("/cabinet/telegram/{$chat->id}", ['notify' => 'all'])->assertRedirect();
        $this->assertSame('all', $chat->fresh()->notify);
        $this->patch("/cabinet/telegram/{$chat->id}", ['notify' => 'whatever'])->assertSessionHasErrors('notify');

        // Группа: тот же код через startgroup, команда приходит как /start@бот.
        $code = $this->linkCode(group: true);
        $this->hook("/start@wc_test_bot {$code}", ['id' => -100123, 'type' => 'supergroup', 'title' => 'Команда'])->assertOk();
        $this->assertSame('Команда', TelegramChat::where('chat_id', -100123)->value('title'));

        $this->delete("/cabinet/telegram/{$chat->id}")->assertRedirect();
        $this->assertSame([-100123], TelegramChat::pluck('chat_id')->all());
    }

    public function test_stop_and_help(): void
    {
        $this->hook('/start '.$this->linkCode());
        $this->hook('/stop')->assertJsonPath('text', 'Уведомления в этом чате отключены.');
        $this->assertSame(0, TelegramChat::count());
        $this->hook('/stop')->assertJsonPath('text', 'Этот чат не подписан на уведомления.');
        $this->hook('/start')->assertJsonPath('text', fn ($t) => str_contains($t, 'Подключить Telegram'));
        $this->hook('привет')->assertJsonPath('text', fn ($t) => str_contains($t, '/stop'));
    }

    public function test_webhook_requires_secret(): void
    {
        $code = $this->linkCode();
        $this->hook("/start {$code}", secret: 'wrong')->assertNotFound();
        $this->postJson('/telegram/webhook', ['message' => ['chat' => ['id' => 1], 'text' => "/start {$code}"]])->assertNotFound();
        $this->assertSame(0, TelegramChat::count());

        config(['services.telegram.webhook_secret' => null]);
        $this->hook("/start {$code}", secret: '')->assertNotFound();

        // Не сообщение (например, правка) — просто 200.
        config(['services.telegram.webhook_secret' => 'hook-secret']);
        $this->postJson('/telegram/webhook', ['update_id' => 2, 'edited_message' => []], ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
            ->assertOk()->assertExactJson([]);
    }

    public function test_cannot_touch_foreign_chat(): void
    {
        $other = new ApiKey(['name' => 'Другой', 'active' => true]);
        $other->issueSecret();
        $other->save();
        $chat = TelegramChat::create(['api_key_id' => $other->id, 'chat_id' => 9, 'notify' => 'found']);

        $this->patch("/cabinet/telegram/{$chat->id}", ['notify' => 'all'])->assertNotFound();
        $this->delete("/cabinet/telegram/{$chat->id}")->assertNotFound();
        $this->assertSame('found', $chat->fresh()->notify);
    }

    public function test_not_configured(): void
    {
        config(['services.telegram' => ['token' => null, 'username' => null, 'webhook_secret' => null]]);
        $this->get('/cabinet')->assertOk()->assertSee('Скоро будет доступно')->assertDontSee('Подключить Telegram');
        $this->post('/cabinet/telegram')->assertRedirect('/cabinet')->assertSessionHas('telegram_error');
    }
}
