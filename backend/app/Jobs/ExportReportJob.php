<?php

namespace App\Jobs;

use App\Models\AppNotification;
use App\Models\ExportJob;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Reports\ReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/**
 * Tenant-aware background export. Context is rebuilt from ids in the payload and the user's CURRENT
 * permissions/locations are re-checked at run time (revocations between queueing and running apply).
 */
class ExportReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 600;

    public function __construct(public int $tenantId, public int $userId, public int $exportJobId) {}

    public function handle(TenantContext $ctx, AccessService $access, ReportService $reports): void
    {
        try {
            $ctx->setTenant($this->tenantId, $this->userId);
            $job = ExportJob::findOrFail($this->exportJobId);
            $user = User::where('tenant_id', $this->tenantId)->findOrFail($this->userId);
            $perm = ReportService::REPORTS[$job->report][0] ?? null;
            $allowedNow = $access->locationIds($user);
            $locs = array_values(array_intersect($job->location_ids ?? [], $allowedNow));
            if (! $user->isActive() || ! $perm || ! $locs || ! $access->has($user, $perm, $locs[0]) || ! $access->has($user, 'reports.export', $locs[0])) {
                $job->forceFill(['status' => 'failed', 'error' => 'Permission no longer granted.'])->save();

                return;
            }
            $ctx->setLocation($locs[0], $allowedNow);
            $data = $reports->run($job->report, $job->filters ?? [], $locs);
            $path = "tenants/{$this->tenantId}/exports/{$job->id}-".str_replace('.', '-', $job->report).'.csv';
            $fh = fopen('php://temp', 'w+');
            fputcsv($fh, $data['columns']);
            foreach ($data['rows'] as $row) {
                fputcsv($fh, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, array_values($row)));
            }
            rewind($fh);
            Storage::disk('local')->put($path, stream_get_contents($fh));
            fclose($fh);
            $job->forceFill(['status' => 'completed', 'file_path' => $path, 'completed_at' => now()])->save();
            AppNotification::create(['user_id' => $user->id, 'type' => 'export_ready', 'title' => 'Export ready: '.$data['title'], 'link' => '/reports?export='.$job->id]);
        } finally {
            $ctx->clear();
        }
    }
}
