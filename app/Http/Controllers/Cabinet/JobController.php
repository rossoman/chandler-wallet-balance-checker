<?php

namespace App\Http\Controllers\Cabinet;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\CheckJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Проверка файлом. Браузер шлёт файл частями по 8 МБ (с докачкой после обрыва);
 * Go начинает проверку сразу и читает файл по мере загрузки.
 * Те же действия доступны по API-ключу: /api/v1/jobs (routes/api.php) — там сообщения всегда на английском
 * (локаль en ставит EnsureApiKey), в кабинете — на языке посетителя.
 */
class JobController extends Controller
{
    public const CHUNK = 8 * 1024 * 1024;

    public const ACTIVE_LIMIT = 3; // одновременно идущих заданий — только на пробном доступе; платный без ограничений

    public function store(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $data = $request->validate([
            'filename' => ['required', 'string', 'max:255', 'regex:/\.(txt|csv|tsv|gz)$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:'.config('checker.job_max_bytes')],
        ], [
            'filename.regex' => __('Use a .txt, .csv or .gz file.'),
            'size.max' => __('The file is too large.'),
        ]);

        if (! $client->isUsable()) {
            return response()->json(['message' => __('Your access has ended: the trial expired or the key was disabled.')], 403);
        }
        $active = $client->isTrial()
            ? CheckJob::where('api_key_id', $client->id)->whereIn('status', ['uploading', 'processing'])->count()
            : 0;
        if ($active >= self::ACTIVE_LIMIT) {
            return response()->json(['message' => __('Trial access allows up to :n checks at a time. Wait for the current ones to finish.', ['n' => self::ACTIVE_LIMIT])], 429);
        }

        $job = CheckJob::create(['api_key_id' => $client->id, 'filename' => basename($data['filename']), 'size' => $data['size']]);
        @mkdir($job->dir(), 0775, true);
        touch($job->inputPath());
        $this->startInGo($job);

        return response()->json(['id' => $job->id, 'uploaded' => 0, 'chunk' => self::CHUNK] + $this->links($request, $job), 201);
    }

    /** PUT /cabinet/jobs/{id}/chunk?offset=N — тело запроса: очередной кусок файла. */
    public function chunk(Request $request, int $id): JsonResponse
    {
        $job = $this->job($request, $id);
        if ($job->status !== 'uploading' && $job->status !== 'processing') {
            return response()->json(['message' => __('This job has already finished.')], 409);
        }
        if ($job->uploaded >= $job->size) {
            return response()->json(['uploaded' => $job->uploaded]);
        }

        $offset = (int) $request->query('offset', -1);
        $body = $request->getContent();
        if (strlen($body) === 0 || strlen($body) > self::CHUNK) {
            return response()->json(['message' => __('Invalid chunk size.')], 422);
        }

        $fh = fopen($job->inputPath(), 'ab');
        flock($fh, LOCK_EX);
        clearstatcache(true, $job->inputPath());
        $current = filesize($job->inputPath());
        if ($offset !== $current) {
            // Повтор после обрыва или гонка — сообщаем, с какого места продолжать.
            flock($fh, LOCK_UN);
            fclose($fh);

            return response()->json(['uploaded' => $current], 409);
        }
        if ($current + strlen($body) > $job->size) {
            flock($fh, LOCK_UN);
            fclose($fh);

            return response()->json(['message' => __('The chunk exceeds the file size.')], 422);
        }
        fwrite($fh, $body);
        fflush($fh);
        $uploaded = $current + strlen($body);
        flock($fh, LOCK_UN);
        fclose($fh);

        $job->forceFill(['uploaded' => $uploaded])->save();
        if ($uploaded === $job->size) {
            touch($job->dir().'/input.done'); // Go дочитает остаток и закончит
            $this->startInGo($job);         // на случай, если сервис перезапускался
        }

        return response()->json(['uploaded' => $uploaded]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $job = $this->job($request, $id);

        return response()->json($job->toStatus() + $this->links($request, $job));
    }

    /** Последние задания клиента (для API). */
    public function index(Request $request): JsonResponse
    {
        $jobs = CheckJob::where('api_key_id', $this->client($request)->id)->latest('id')->limit(50)->get();

        return response()->json(['data' => $jobs->map(fn (CheckJob $j) => $j->toStatus() + $this->links($request, $j))->all()]);
    }

    /** Ссылки для API: куда слать части, где статус и результат. */
    private function links(Request $request, CheckJob $job): array
    {
        if (! $request->is('api/*')) {
            return [];
        }

        return [
            'upload_url' => route('api.jobs.chunk', $job->id),
            'status_url' => route('api.jobs.show', $job->id),
            'result_url' => $job->status === 'done' ? route('api.jobs.result', $job->id) : null,
        ] + ($job->groups !== null ? ['groups_url' => route('api.jobs.groups', $job->id)] : []);
    }

    /**
     * GET /api/v1/jobs/{id}/groups — итоги по группам (по 1000, next_page_url — следующая страница).
     * ?found=1 — только группы, где нашлись адреса с балансом.
     */
    public function groups(Request $request, int $id): JsonResponse
    {
        $job = $this->job($request, $id);
        abort_if($job->groups === null, 404, 'This job has no groups.');

        $page = $job->groupRows()->when($request->boolean('found'), fn ($q) => $q->where('found', '>', 0))
            ->simplePaginate(1000)->withQueryString();

        return response()->json([
            'status' => $job->status, // итоги окончательные, когда status = done
            'data' => collect($page->items())->map->toApi()->all(),
            'next_page_url' => $page->nextPageUrl(),
        ]);
    }

    public function download(Request $request, int $id)
    {
        $job = $this->job($request, $id);
        abort_unless($job->status === 'done', 404);

        $name = pathinfo($job->filename, PATHINFO_FILENAME);
        $name = preg_replace('/\.(txt|csv|tsv)$/i', '', $name);

        $file = $name.'-with-balance.csv.gz';

        // Ничего не нашлось — файл на диске не хранится, отдаём пустой результат (один заголовок).
        if ($job->found === 0) {
            $header = 'address,network,balance,balance_formatted,as_of'.($job->groups !== null ? ',group_id,comment' : '')."\n";

            return response(gzencode($header), 200, [
                'Content-Type' => 'application/gzip',
                'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file, Str::ascii($file)),
            ]);
        }
        abort_unless(is_file($job->resultPath('found')), 404);

        // За nginx файл отдаёт сам nginx (X-Accel-Redirect): PHP только проверил доступ.
        // Через Octane большой файл шёл бы ~1 МБ/с. Заголовок ставит nginx, клиент его подменить не может.
        $accel = (string) $request->header('X-Checker-Accel');
        if (str_starts_with($accel, '/')) {
            return response('', 200, [
                'X-Accel-Redirect' => rtrim($accel, '/')."/{$job->id}/found.csv.gz",
                'Content-Type' => 'application/gzip',
                'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file, Str::ascii($file)),
            ]);
        }

        return response()->download($job->resultPath('found'), $file, ['Content-Type' => 'application/gzip']);
    }

    /** Первые N найденных адресов — для показа в кабинете без скачивания. */
    public static function preview(CheckJob $job, int $limit = 20): array
    {
        $path = $job->resultPath('found');
        if ($job->status !== 'done' || ! is_file($path)) {
            return [];
        }
        $gz = gzopen($path, 'rb');
        gzgets($gz); // заголовок
        $rows = [];
        while (count($rows) < $limit && ($line = gzgets($gz)) !== false) {
            $rows[] = str_getcsv(trim($line), ',', '"', '');
        }
        gzclose($gz);

        return $rows;
    }

    private function startInGo(CheckJob $job): void
    {
        try {
            Http::timeout(3)->post(rtrim((string) config('checker.go_url'), '/')."/internal/jobs/{$job->id}/start");
        } catch (Throwable) {
            // Go подхватит задание сам при старте (незавершённые задания он продолжает).
        }
    }

    private function client(Request $request): ApiKey
    {
        return $request->attributes->get('client');
    }

    private function job(Request $request, int $id): CheckJob
    {
        return CheckJob::where('api_key_id', $this->client($request)->id)->findOrFail($id);
    }
}
