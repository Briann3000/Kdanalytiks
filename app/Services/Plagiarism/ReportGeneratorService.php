<?php

namespace App\Services\Plagiarism;

use App\Models\PlagiarismScan;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

class ReportGeneratorService
{
    public function __construct(
        private readonly ?SimilarityDetectionService $similarityService = null
    ) {
    }

    /**
     * Generate downloadable PDF originality & writing pattern report
     */
    public function generatePdf(PlagiarismScan $scan): \Illuminate\Http\Response
    {
        $scan->load([
            'matches' => function ($q) {
                $q->where('is_excluded', false)->orderBy('start_offset', 'asc');
            },
            'user',
            'organization'
        ]);

        $similarityService = $this->similarityService ?? app(SimilarityDetectionService::class);
        $breakdown = $similarityService->calculateDetailedBreakdown($scan->content, $scan->matches->all(), $scan);
        $metadata = is_array($scan->summary_metadata) ? $scan->summary_metadata : [];
        $aiAnalysis = is_array($metadata['ai_analysis'] ?? null) ? $metadata['ai_analysis'] : [];

        $activeIdMap = array_flip($breakdown['active_match_ids']);
        $activeMatches = $scan->matches->filter(fn($m) => isset($activeIdMap[$m->id]))->values();

        $pdf = Pdf::loadView('plagiarism.pdf', [
            'scan' => $scan,
            'matches' => $activeMatches,
            'metadata' => $metadata,
            'breakdown' => $breakdown,
            'aiAnalysis' => $aiAnalysis,
        ]);

        $pdf->setPaper('a4', 'portrait');
        $pdf->setOption('isHtml5ParserEnabled', true);
        $pdf->setOption('isRemoteEnabled', true);

        $safeTitle = \Illuminate\Support\Str::slug($scan->title ?: 'similarity-report');
        $filename = "KDAnalytiks_Originality_Report_{$safeTitle}_{$scan->id}.pdf";

        return $pdf->download($filename);
    }
}
