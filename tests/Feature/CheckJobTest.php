<?php

namespace Tests\Feature;

use App\Http\Controllers\Cabinet\JobController;
use App\Models\ApiKey;
use App\Models\CheckJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckJobTest extends TestCase
{
    use RefreshDatabase;

    private ApiKey $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['checker.go_url' => 'http://go.test']);
        Http::fake(['go.test/internal/jobs/*' => Http::response('', 202)]);

        $key = new ApiKey(['name' => 'Клиент', 'active' => true, 'trial_days' => 30]);
        $key->issueSecret();
        $token = basename(parse_url($key->issueInvite(), PHP_URL_PATH));
        $key->save();
        $this->post("/invite/{$token}");
        $this->client = $key->fresh();
    }

    protected function tearDown(): void
    {
        foreach (CheckJob::all() as $job) {
            @array_map('unlink', glob($job->dir().'/*'));
            @rmdir($job->dir());
        }
        parent::tearDown();
    }

    private function create(string $name = 'list.txt', int $size = 30): CheckJob
    {
        $r = $this->postJson('/cabinet/jobs', ['filename' => $name, 'size' => $size])->assertCreated();

        return CheckJob::findOrFail($r->json('id'));
    }

    private function putChunk(CheckJob $job, int $offset, string $body)
    {
        return $this->call('PUT', "/cabinet/jobs/{$job->id}/chunk?offset={$offset}", [], [], [],
            ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    public function test_create_starts_go_immediately(): void
    {
        $job = $this->create();
        $this->assertSame('uploading', $job->status);
        $this->assertFileExists($job->inputPath());
        Http::assertSent(fn ($r) => $r->url() === "http://go.test/internal/jobs/{$job->id}/start");
    }

    public function test_rejects_wrong_type_and_expired_access(): void
    {
        $this->postJson('/cabinet/jobs', ['filename' => 'list.exe', 'size' => 10])->assertUnprocessable();
        $this->postJson('/cabinet/jobs', ['filename' => 'list.gz', 'size' => config('checker.job_max_bytes') + 1])->assertUnprocessable();
        $this->client->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/cabinet/jobs', ['filename' => 'list.txt', 'size' => 10])->assertForbidden();
    }

    public function test_limit_of_parallel_jobs(): void
    {
        foreach (range(1, JobController::ACTIVE_LIMIT) as $i) {
            $this->create("f{$i}.txt");
        }
        $this->postJson('/cabinet/jobs', ['filename' => 'more.txt', 'size' => 10])->assertStatus(429);
    }

    public function test_chunked_upload_with_resume_and_done_marker(): void
    {
        $data = "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\n1A1z\n"; // 40 байт
        $job = $this->create('list.txt', strlen($data));

        $this->putChunk($job, 0, substr($data, 0, 16))->assertOk()->assertJson(['uploaded' => 16]);
        // Обрыв: клиент повторяет ту же часть — сервер подсказывает, откуда продолжать.
        $this->putChunk($job, 0, substr($data, 0, 16))->assertStatus(409)->assertJson(['uploaded' => 16]);
        $this->putChunk($job, 5, 'xx')->assertStatus(409)->assertJson(['uploaded' => 16]);
        $this->assertFileDoesNotExist($job->dir().'/input.done');

        $this->putChunk($job, 16, substr($data, 16))->assertOk()->assertJson(['uploaded' => strlen($data)]);
        $this->assertSame($data, file_get_contents($job->inputPath()));
        $this->assertFileExists($job->dir().'/input.done');
        $this->assertSame(strlen($data), $job->fresh()->uploaded);

        // Лишнее сверх размера не принимается.
        $this->putChunk($job, strlen($data), 'zz')->assertOk()->assertJson(['uploaded' => strlen($data)]);
        $this->assertSame($data, file_get_contents($job->inputPath()));
    }

    public function test_status_download_and_preview_only_for_owner(): void
    {
        $job = $this->create();
        $gz = gzopen($job->resultPath('found'), 'wb');
        gzwrite($gz, "address,network,balance,balance_formatted,as_of\n34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00\n");
        gzclose($gz);

        $this->get("/cabinet/jobs/{$job->id}/found.csv.gz")->assertNotFound(); // ещё не готово
        $job->forceFill(['status' => 'done', 'found' => 1, 'lines' => 2, 'valid' => 1, 'btc_sat' => 24859759262947])->save();

        $this->getJson("/cabinet/jobs/{$job->id}")->assertOk()->assertJson(['status' => 'done', 'found' => 1, 'btc' => '248597.59262947']);
        $this->get("/cabinet/jobs/{$job->id}/found.csv.gz")->assertOk()->assertDownload('list-with-balance.csv.gz');
        $this->assertSame('248597.59262947', JobController::preview($job)[0][3]);
        $this->get('/cabinet')->assertOk()->assertSee('Скачать адреса с балансом')->assertSee('34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo');

        // Чужой клиент задания не видит.
        $other = new ApiKey(['name' => 'Другой', 'active' => true]);
        $other->issueSecret();
        $t = basename(parse_url($other->issueInvite(), PHP_URL_PATH));
        $other->save();
        $this->post("/invite/{$t}");
        $this->getJson("/cabinet/jobs/{$job->id}")->assertNotFound();
        $this->get("/cabinet/jobs/{$job->id}/found.csv.gz")->assertNotFound();
    }
}
