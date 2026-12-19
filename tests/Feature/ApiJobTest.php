<?php

namespace Tests\Feature;

use App\Http\Controllers\Cabinet\JobController;
use App\Models\ApiKey;
use App\Models\CheckJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Проверка файлом по API-ключу: /api/v1/jobs. */
class ApiJobTest extends TestCase
{
    use RefreshDatabase;

    private ApiKey $key;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        config(['checker.go_url' => 'http://go.test']);
        Http::fake(['go.test/internal/jobs/*' => Http::response('', 202)]);

        $this->key = new ApiKey(['name' => 'Платный', 'active' => true]);
        $this->secret = $this->key->issueSecret();
        $this->key->save();
    }

    protected function tearDown(): void
    {
        foreach (CheckJob::all() as $job) {
            @array_map('unlink', glob($job->dir().'/*'));
            @rmdir($job->dir());
        }
        parent::tearDown();
    }

    private function h(?string $secret = null): array
    {
        return ['X-API-Key' => $secret ?? $this->secret];
    }

    private function putChunk(int $id, int $offset, string $body, array $headers)
    {
        $server = ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('PUT', "/api/v1/jobs/{$id}/chunk?offset={$offset}", [], [], [], $server, $body);
    }

    public function test_full_flow_by_key(): void
    {
        $data = "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\n1A1z\n";
        $r = $this->postJson('/api/v1/jobs', ['filename' => 'list.txt', 'size' => strlen($data)], $this->h())
            ->assertCreated()->assertJson(['uploaded' => 0, 'chunk' => JobController::CHUNK]);
        $id = $r->json('id');
        $this->assertStringEndsWith("/api/v1/jobs/{$id}/chunk", $r->json('upload_url'));
        $this->assertNull($r->json('result_url'));

        $this->putChunk($id, 0, substr($data, 0, 10), $this->h())->assertOk()->assertJson(['uploaded' => 10]);
        $this->putChunk($id, 0, substr($data, 0, 10), $this->h())->assertStatus(409)->assertJson(['uploaded' => 10]);
        $this->putChunk($id, 10, substr($data, 10), $this->h())->assertOk()->assertJson(['uploaded' => strlen($data)]);
        $job = CheckJob::findOrFail($id);
        $this->assertFileExists($job->dir().'/input.done');

        $this->get("/api/v1/jobs/{$id}/result", $this->h())->assertNotFound();
        $gz = gzopen($job->resultPath('found'), 'wb');
        gzwrite($gz, "address,network,balance,balance_formatted,as_of\n");
        gzclose($gz);
        $job->forceFill(['status' => 'done', 'lines' => 2, 'valid' => 1, 'found' => 1, 'btc_sat' => 24859759262947])->save();

        $this->getJson("/api/v1/jobs/{$id}", $this->h())->assertOk()->assertJson([
            'status' => 'done', 'found' => 1, 'btc_sat' => 24859759262947, 'eth_wei' => '0',
            'result_url' => route('api.jobs.result', $id),
        ]);
        $this->getJson('/api/v1/jobs', $this->h())->assertOk()->assertJsonPath('data.0.id', $id);
        $this->get("/api/v1/jobs/{$id}/result", $this->h())->assertOk()->assertDownload('list-with-balance.csv.gz');
        // За nginx файл отдаёт nginx: Laravel только проверяет доступ.
        $this->get("/api/v1/jobs/{$id}/result", $this->h() + ['X-Checker-Accel' => '/_jobs/'])->assertOk()
            ->assertHeader('X-Accel-Redirect', "/_jobs/{$id}/found.csv.gz")
            ->assertHeader('Content-Disposition', 'attachment; filename=list-with-balance.csv.gz');
        // Bearer тоже принимается.
        $this->getJson("/api/v1/jobs/{$id}", ['Authorization' => 'Bearer '.$this->secret])->assertOk();
    }

    public function test_auth_errors_and_foreign_jobs(): void
    {
        $this->postJson('/api/v1/jobs', ['filename' => 'a.txt', 'size' => 5])->assertUnauthorized();
        $this->postJson('/api/v1/jobs', ['filename' => 'a.txt', 'size' => 5], $this->h('wc_wrong'))
            ->assertUnauthorized()->assertJson(['message' => 'Invalid API key.']);

        $id = $this->postJson('/api/v1/jobs', ['filename' => 'a.txt', 'size' => 5], $this->h())->json('id');
        $other = new ApiKey(['name' => 'Другой', 'active' => true]);
        $otherSecret = $other->issueSecret();
        $other->save();
        $this->getJson("/api/v1/jobs/{$id}", $this->h($otherSecret))->assertNotFound();
        $this->putChunk($id, 0, 'abcde', $this->h($otherSecret))->assertNotFound();

        $this->key->update(['active' => false]);
        $this->getJson("/api/v1/jobs/{$id}", $this->h())->assertForbidden()->assertJson(['message' => 'API key is disabled.']);
        $this->key->update(['active' => true, 'expires_at' => now()->subMinute()]);
        $this->getJson("/api/v1/jobs/{$id}", $this->h())->assertForbidden()->assertJson(['message' => 'API key has expired.']);
    }

    public function test_paid_key_has_no_limits_trial_has(): void
    {
        foreach (range(1, JobController::ACTIVE_LIMIT + 5) as $i) {
            $this->postJson('/api/v1/jobs', ['filename' => "f{$i}.txt", 'size' => 5], $this->h())->assertCreated();
        }
        foreach (range(1, 70) as $i) { // больше любого лимита в минуту
            $this->getJson('/api/v1/jobs', $this->h())->assertOk();
        }

        $trial = new ApiKey(['name' => 'Пробный', 'active' => true, 'trial_days' => 30]);
        $trialSecret = $trial->issueSecret();
        $trial->save();
        $trial->forceFill(['activated_at' => now(), 'expires_at' => now()->addDays(30)])->save();
        foreach (range(1, JobController::ACTIVE_LIMIT) as $i) {
            $this->postJson('/api/v1/jobs', ['filename' => "t{$i}.txt", 'size' => 5], $this->h($trialSecret))->assertCreated();
        }
        $this->postJson('/api/v1/jobs', ['filename' => 'more.txt', 'size' => 5], $this->h($trialSecret))->assertStatus(429);
    }

    public function test_docs_page(): void
    {
        $this->get('/docs')->assertOk()->assertSee('/api/v1/jobs')->assertSee('/api/v1/batches')->assertSee('check-file.py')->assertSee('только адреса с балансом', false);
        $this->get('/')->assertOk()->assertSee(route('docs'));
    }

    public function test_groups_endpoint(): void
    {
        $job = CheckJob::create(['api_key_id' => $this->key->id, 'filename' => 'batch.txt', 'size' => 10]);
        $job->forceFill(['groups' => 3, 'status' => 'done', 'found' => 2])->save();
        $rows = [
            ['idx' => 0, 'ext_id' => 'a1f3', 'comment' => 'office', 'addresses' => 2, 'found' => 2, 'btc_sat' => 150000000, 'eth_wei' => '1000000000000000000'],
            ['idx' => 1, 'ext_id' => 'b7c9', 'comment' => null, 'addresses' => 5, 'found' => 0, 'btc_sat' => 0, 'eth_wei' => '0'],
            ['idx' => 2, 'ext_id' => '', 'comment' => 'home', 'addresses' => 1, 'found' => 1, 'btc_sat' => 1, 'eth_wei' => '0'],
        ];
        foreach ($rows as $r) {
            \DB::table('check_job_groups')->insert($r + ['check_job_id' => $job->id]);
        }

        $this->getJson("/api/v1/jobs/{$job->id}", $this->h())->assertOk()
            ->assertJson(['groups' => 3, 'groups_url' => route('api.jobs.groups', $job->id)]);

        $this->getJson("/api/v1/jobs/{$job->id}/groups", $this->h())->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('next_page_url', null)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', ['id' => 'a1f3', 'comment' => 'office', 'addresses' => 2, 'found' => 2,
                'btc' => \App\Support\Btc::short(150000000), 'eth' => \App\Support\Eth::short('1000000000000000000'),
                'btc_sat' => 150000000, 'eth_wei' => '1000000000000000000']);

        $this->getJson("/api/v1/jobs/{$job->id}/groups?found=1", $this->h())->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.1.comment', 'home');

        // Без групп — 404; чужое задание — 404.
        $plain = CheckJob::create(['api_key_id' => $this->key->id, 'filename' => 'x.txt', 'size' => 1]);
        $this->getJson("/api/v1/jobs/{$plain->id}", $this->h())->assertOk()->assertJson(['groups' => null])->assertJsonMissingPath('groups_url');
        $this->getJson("/api/v1/jobs/{$plain->id}/groups", $this->h())->assertNotFound();
        $other = new ApiKey(['name' => 'Другой', 'active' => true]);
        $otherSecret = $other->issueSecret();
        $other->save();
        $this->getJson("/api/v1/jobs/{$job->id}/groups", $this->h($otherSecret))->assertNotFound();
    }

    /** Ничего не нашлось — файла на диске нет, результат (один заголовок) собирается на лету. */
    public function test_empty_result_without_file(): void
    {
        $job = CheckJob::create(['api_key_id' => $this->key->id, 'filename' => 'list.txt', 'size' => 10]);
        $job->forceFill(['status' => 'done', 'lines' => 5, 'found' => 0])->save();
        $this->assertFileDoesNotExist($job->resultPath('found'));

        $r = $this->get("/api/v1/jobs/{$job->id}/result", $this->h() + ['X-Checker-Accel' => '/_jobs/'])->assertOk()
            ->assertDownload('list-with-balance.csv.gz')->assertHeaderMissing('X-Accel-Redirect');
        $this->assertSame("address,network,balance,balance_formatted,as_of\n", gzdecode($r->getContent()));

        $job->forceFill(['groups' => 2])->save();
        $r = $this->get("/api/v1/jobs/{$job->id}/result", $this->h())->assertOk();
        $this->assertSame("address,network,balance,balance_formatted,as_of,group_id,comment\n", gzdecode($r->getContent()));
    }
}
