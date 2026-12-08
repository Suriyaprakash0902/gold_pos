<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Jobs\ExportReportJob;
use App\Models\ExportJob;
use App\Services\Audit\AuditService;
use App\Services\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ReportController extends ApiController
{
    public function __construct(private ReportService $reports, private AuditService $audit) {}

    public function index(): JsonResponse
    {
        $list = collect(ReportService::REPORTS)->filter(fn ($r) => $this->can($r[0]))
            ->map(fn ($r, $k) => ['key' => $k, 'label' => $r[1], 'group' => $r[2]])->values();

        return $this->ok(['reports' => $list, 'can_export' => $this->can('reports.export')]);
    }

    private function locations(Request $r): array
    {
        $allowed = $this->ctx()->allowedLocationIds();
        $req = $this->locationFilter($r);

        return $req ? array_values(array_intersect($req, $allowed)) : $allowed;
    }

    private function filters(Request $r): array
    {
        return $r->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'metal_id' => ['nullable', 'integer'], 'purity_id' => ['nullable', 'integer'], 'category_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'], 'supplier_id' => ['nullable', 'integer'], 'cashier_id' => ['nullable', 'integer'],
            'method' => ['nullable', 'string', 'max:16'],
        ]);
    }

    public function run(Request $r, string $key): JsonResponse
    {
        abort_unless(isset(ReportService::REPORTS[$key]), 404);
        $this->authorizePerm(ReportService::REPORTS[$key][0]);

        return $this->ok($this->reports->run($key, $this->filters($r), $this->locations($r)));
    }

    /** Small exports stream immediately; anything larger is queued. */
    public function export(Request $r, string $key)
    {
        abort_unless(isset(ReportService::REPORTS[$key]), 404);
        $this->authorizePerm(ReportService::REPORTS[$key][0]);
        $this->authorizePerm('reports.export');
        $f = $this->filters($r);
        $locs = $this->locations($r);
        $this->audit->log('report.exported', 'Report', null, ['report' => $key, 'filters' => $f, 'locations' => $locs]);

        if ($r->boolean('background')) {
            $job = ExportJob::create(['user_id' => $r->user()->id, 'report' => $key, 'format' => 'csv', 'filters' => $f, 'location_ids' => $locs, 'status' => 'queued']);
            ExportReportJob::dispatch($this->ctx()->tenantId(), $r->user()->id, $job->id);

            return response()->json(['message' => 'Export queued. You will be notified when it is ready.', 'data' => $job], 202);
        }
        $data = $this->reports->run($key, $f, $locs);

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel UTF-8
            fputcsv($out, [$data['title'].' ('.$data['from'].' to '.$data['to'].')']);
            fputcsv($out, $data['columns']);
            foreach ($data['rows'] as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, array_values($row)));
            }
            if ($data['totals']) {
                fputcsv($out, array_map(fn ($c) => $data['totals'][$c] ?? '', $data['columns']));
            }
            fclose($out);
        }, str_replace('.', '-', $key).'-'.$data['from'].'-'.$data['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exports(Request $r): JsonResponse
    {
        return $this->page(ExportJob::where('user_id', $r->user()->id), $r, null, ['id'], '-id');
    }

    public function download(Request $r, ExportJob $export)
    {
        if ((int) $export->user_id !== $r->user()->id || $export->status !== 'completed' || ! str_starts_with((string) $export->file_path, 'tenants/'.$this->ctx()->tenantId().'/')) {
            abort(404);
        }
        $this->audit->log('report.downloaded', $export);

        return Storage::disk('local')->download($export->file_path);
    }
}
