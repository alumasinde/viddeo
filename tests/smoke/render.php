<?php
// End-to-end render smoke test: user -> media ingest -> processing -> video project -> export -> render.
declare(strict_types=1);

use App\Core\Queue\JobContext;
use App\Jobs\ProcessMediaJob;
use App\Jobs\RenderVideoJob;
use App\Services\AuthService;
use App\Services\Media\MediaService;
use App\Services\ProjectService;
use App\Services\Render\ExportService;
use App\Core\Database\Database;

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$db = app(Database::class);
$tmp = sys_get_temp_dir() . '/viddeo-render-src.mp4';
exec('ffmpeg -loglevel error -y -f lavfi -i testsrc=duration=3:size=640x360:rate=25 -f lavfi -i sine=frequency=440:duration=3 -shortest -c:v libx264 -c:a aac ' . escapeshellarg($tmp));
$user = app(AuthService::class)->register('Render Test', 'render' . time() . '@example.com', 'supersecret123');
$wsId = (int) $db->fetchValue('SELECT workspace_id FROM workspace_members WHERE user_id = ? LIMIT 1', [$user['id']]);
$asset = app(MediaService::class)->ingest($user, $wsId, $tmp, 'clip.mp4');
$jobRow = $db->fetch("SELECT id, payload FROM jobs WHERE queue = 'media' ORDER BY id DESC LIMIT 1");
app(ProcessMediaJob::class)->handle(json_decode($jobRow['payload'], true), new JobContext($db, (int) $jobRow['id'], 1, 'smoke'));
$projects = app(ProjectService::class);
$project = $projects->create($user, $wsId, 'video', 'Render smoke', 'video-16x9', null, null);
$project = $projects->findForUser($project['uuid'], $user, 'editor');
$doc = $projects->openDocument($project, $user);
$v = $doc['tracks'][1]['id'];
$t = $doc['tracks'][0]['id'];
$doc['clips'] = [
    ['id' => 'cl_1', 'track_id' => $v, 'kind' => 'video', 'asset' => $asset['uuid'], 'start_ms' => 0, 'duration_ms' => 3000, 'in_ms' => 0, 'speed' => 1, 'fade_in_ms' => 500, 'filters' => ['saturation' => 1.4], 'transform' => ['x' => 0.5, 'y' => 0.5, 'scale' => 0.6, 'rotation' => 0, 'opacity' => 1], 'keyframes' => ['x' => [['t' => 0, 'v' => 0.3, 'ease' => 'linear'], ['t' => 3000, 'v' => 0.7, 'ease' => 'linear']]]],
    ['id' => 'cl_2', 'track_id' => $t, 'kind' => 'text', 'start_ms' => 500, 'duration_ms' => 2000, 'transition_in' => ['type' => 'slideleft', 'duration_ms' => 500], 'text' => ['content' => "Nissan X-Trail\nfrom KES 6,500/day", 'fontSize' => 90, 'color' => '#ffffff', 'strokeWidth' => 3], 'transform' => ['x' => 0.5, 'y' => 0.8, 'scale' => 1, 'rotation' => 0, 'opacity' => 1]],
];
$doc['duration_ms'] = 3000;
$doc['clips'][] = ['id' => 'cl_3', 'track_id' => $t, 'kind' => 'text', 'start_ms' => 0, 'duration_ms' => 1500, 'text' => ['content' => 'Book today', 'fontSize' => 40, 'subtitle' => true]];
$projects->saveDocument($project, $user, $doc, (int) $project['revision'], true);
$project = $projects->findForUser($project['uuid'], $user, 'editor');
$export = app(ExportService::class)->createVideoExport($project, $user, ['format' => $argv[1] ?? 'mp4', 'resolution' => 720, 'fps' => 30]);
$job = $db->fetch("SELECT id, payload FROM jobs WHERE queue = 'render' ORDER BY id DESC LIMIT 1");
app(RenderVideoJob::class)->handle(json_decode($job['payload'], true), new JobContext($db, (int) $job['id'], 1, 'smoke'));
$e = $db->fetch('SELECT status, progress, output_path, output_size_bytes FROM exports WHERE uuid = ?', [$export['uuid']]);
echo json_encode($e), PHP_EOL;
echo shell_exec('ffprobe -v error -show_entries stream=codec_name,width,height,duration -of compact ' . escapeshellarg(base_path('storage/exports/' . $e['output_path'])));
