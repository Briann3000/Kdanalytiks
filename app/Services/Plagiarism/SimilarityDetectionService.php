<?php

namespace App\Services\Plagiarism;

use App\Models\PlagiarismScan;
use App\Models\PlagiarismMatch;
use App\Services\Ai\UnifiedAiDetectorService;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SimilarityDetectionService
{
    private readonly WebDocumentScraperService $webScraper;
    private readonly DeepTextAlignmentService $textAlignment;

    public function __construct(
        private readonly AcademicTextPreprocessor $preprocessor,
        ?WebDocumentScraperService $webScraper = null,
        ?DeepTextAlignmentService $textAlignment = null,
        private readonly ?UnifiedAiDetectorService $aiDetector = null
    ) {
        $this->webScraper = $webScraper ?? new WebDocumentScraperService();
        $this->textAlignment = $textAlignment ?? new DeepTextAlignmentService();
    }

    /**
     * Run full dual detection scan (Concurrent Multi-Engine Plagiarism Search + Section-Level AI Detection)
     */
    public function executeScan(PlagiarismScan $scan): PlagiarismScan
    {
        try {
            $scan->update(['status' => 'processing']);

            // 1. Academic Preprocessing & Segmentation
            $preprocessed = $this->preprocessor->preprocess(
                $scan->content,
                (bool) $scan->exclude_quotes,
                (bool) $scan->exclude_references,
                $scan->min_words_threshold ?? 8,
                (bool) ($scan->exclude_citations ?? true)
            );

            $segments = $preprocessed['segments'];
            $totalWords = $preprocessed['total_words'];
            $bibliographyOffset = $preprocessed['bibliography_offset'];

            $scan->update([
                'word_count' => $totalWords,
                'character_count' => $preprocessed['total_characters'],
            ]);

            // 2. Concurrent Multi-Source Search & Deep Document Alignment
            $matches = $this->detectMatches($scan, $segments);

            // 3. Full-Document Section-Level AI Detection (excluding References section)
            $aiDetector = $this->aiDetector ?? app(UnifiedAiDetectorService::class);
            $aiAnalysis = $aiDetector->analyze($scan->content, $bibliographyOffset);
            $aiScore = $aiAnalysis['aiProbability'] ?? 0.0;

            // 4. Calculate Net Similarity & Category Breakdown (non-overlapping)
            $breakdown = $this->calculateDetailedBreakdown($scan->content, $matches, $scan);
            $similarityPercentage = $breakdown['similarity_percentage'];

            // 5. Build Grouped Sources & Rich Summary Metadata
            $summaryMetadata = $this->compileSummaryMetadata(
                $matches,
                $aiAnalysis,
                $breakdown,
                $totalWords,
                $bibliographyOffset
            );

            $scan->update([
                'similarity_percentage' => $similarityPercentage,
                'ai_percentage' => $aiScore,
                'status' => 'completed',
                'summary_metadata' => $summaryMetadata,
            ]);

            return $scan->fresh(['matches']);
        } catch (Throwable $e) {
            Log::error('Plagiarism scan failed: ' . $e->getMessage(), [
                'scan_id' => $scan->id,
                'trace' => $e->getTraceAsString(),
            ]);

            $scan->update([
                'status' => 'failed',
                'error_message' => 'Scan error: ' . $e->getMessage(),
            ]);

            return $scan;
        }
    }

    /**
     * Detect candidate matches across Web & Scholarly sources using concurrent search + full-page alignment
     */
    private function detectMatches(PlagiarismScan $scan, array $segments): array
    {
        $createdMatches = [];
        $searchableSegments = array_values(array_filter($segments, fn($s) => !$s['is_excluded'] && $s['word_count'] >= 5));
        $totalSearchable = count($searchableSegments);

        if ($totalSearchable === 0) {
            return [];
        }

        // Step 1: Discover candidate URLs concurrently across up to 24 strategic anchors
        $candidateUrls = $this->discoverCandidateUrlsConcurrently($searchableSegments);

        // Step 2: Scrape top 15 candidate web pages concurrently via Http::pool()
        $topCandidates = array_slice($candidateUrls, 0, 15);
        $urlsToScrape = array_values(array_filter(array_map(fn($c) => $c['url'] ?? '', $topCandidates)));
        $scrapedMap = $this->webScraper->fetchMultipleCleanTexts($urlsToScrape, 6);

        $scrapedPages = [];
        foreach ($topCandidates as $urlInfo) {
            $url = $urlInfo['url'] ?? '';
            $fullText = $scrapedMap[$url] ?? '';
            // Fallback to snippet/abstract (especially valuable for OpenAlex academic papers)
            $effectiveText = !empty($fullText) ? $fullText : ($urlInfo['content'] ?? '');
            if (!empty(trim($effectiveText))) {
                $scrapedPages[] = [
                    'url' => $url,
                    'title' => $urlInfo['title'] ?? (parse_url($url, PHP_URL_HOST) ?: 'Web Source'),
                    'domain' => parse_url($url, PHP_URL_HOST) ?: 'web-source.org',
                    'full_text' => $effectiveText,
                    'type' => $urlInfo['type'] ?? 'web',
                ];
            }
        }

        // Step 3: Deep Document-to-Document Alignment for EVERY searchable segment (keep best match per segment)
        $minWordsThreshold = max(4, (int) ($scan->min_words_threshold ?? 6));
        $excludedDomains = is_array($scan->excluded_domains)
            ? array_map('strtolower', $scan->excluded_domains)
            : [];

        $unmatchedSegments = [];

        foreach ($searchableSegments as $seg) {
            $bestHit = null;

            foreach ($scrapedPages as $page) {
                if (in_array(strtolower($page['domain']), $excludedDomains, true)) {
                    continue;
                }

                $alignment = $this->textAlignment->alignSegmentAgainstDocument($seg, $page['full_text'], $minWordsThreshold);
                if ($alignment && $alignment['similarity_score'] >= 42.0) {
                    if ($bestHit === null || $alignment['similarity_score'] > $bestHit['alignment']['similarity_score']) {
                        $bestHit = [
                            'page' => $page,
                            'alignment' => $alignment,
                        ];
                    }
                    if ($alignment['similarity_score'] >= 95.0) {
                        break;
                    }
                }
            }

            if ($bestHit !== null) {
                $page = $bestHit['page'];
                $alignment = $bestHit['alignment'];
                $createdMatches[] = PlagiarismMatch::create([
                    'scan_id' => $scan->id,
                    'source_url' => $page['url'],
                    'source_title' => $page['title'],
                    'source_domain' => $page['domain'],
                    'matched_text' => $alignment['matched_snippet'],
                    'original_snippet' => $seg['text'],
                    'similarity_score' => $alignment['similarity_score'],
                    'start_offset' => $seg['start_offset'],
                    'end_offset' => $seg['end_offset'],
                    'word_count' => $seg['word_count'],
                    'match_type' => $page['type'],
                    'match_category' => $alignment['match_category'] ?? 'identical',
                    'is_excluded' => false,
                ]);
            } else {
                $unmatchedSegments[] = $seg;
            }
        }

        // Step 4: Targeted concurrent fallback search on up to 16 evenly spaced unmatched segments
        if (!empty($unmatchedSegments) && count($createdMatches) < 120) {
            $fallbackSample = $this->sampleSegments($unmatchedSegments, 16);
            $fallbackResultsMap = $this->runConcurrentSearchBatch($fallbackSample, false);

            foreach ($fallbackSample as $idx => $seg) {
                if (count($createdMatches) >= 120) {
                    break;
                }
                $results = $fallbackResultsMap[$idx] ?? [];
                $bestDirect = null;

                foreach ($results as $res) {
                    $domain = parse_url($res['url'] ?? '', PHP_URL_HOST) ?? 'web-source.org';
                    if (in_array(strtolower($domain), $excludedDomains, true)) {
                        continue;
                    }

                    $alignment = $this->textAlignment->alignSegmentAgainstDocument($seg, (string) ($res['content'] ?? ''), 4);
                    $simScore = $alignment ? $alignment['similarity_score'] : $this->computeStringSimilarity($seg['text'], (string) ($res['content'] ?? ''));

                    if ($simScore >= 42.0) {
                        $category = $alignment['match_category']
                            ?? $this->textAlignment->classifyScore($simScore, $seg['text'], (string) ($res['content'] ?? ''));

                        if ($bestDirect === null || $simScore > $bestDirect['score']) {
                            $bestDirect = [
                                'res' => $res,
                                'domain' => $domain,
                                'score' => round($simScore, 1),
                                'category' => $category,
                                'snippet' => $alignment['matched_snippet'] ?? mb_substr((string) ($res['content'] ?? ''), 0, 500),
                            ];
                        }
                    }
                }

                if ($bestDirect !== null) {
                    $createdMatches[] = PlagiarismMatch::create([
                        'scan_id' => $scan->id,
                        'source_url' => $bestDirect['res']['url'] ?? '',
                        'source_title' => $bestDirect['res']['title'] ?? $bestDirect['domain'],
                        'source_domain' => $bestDirect['domain'],
                        'matched_text' => $bestDirect['snippet'],
                        'original_snippet' => $seg['text'],
                        'similarity_score' => $bestDirect['score'],
                        'start_offset' => $seg['start_offset'],
                        'end_offset' => $seg['end_offset'],
                        'word_count' => $seg['word_count'],
                        'match_type' => $bestDirect['res']['type'] ?? 'web',
                        'match_category' => $bestDirect['category'],
                        'is_excluded' => false,
                    ]);
                }
            }
        }

        return $createdMatches;
    }

    /**
     * Sample up to N evenly spaced segments across the manuscript
     */
    private function sampleSegments(array $segments, int $maxSamples): array
    {
        $total = count($segments);
        if ($total <= $maxSamples) {
            return $segments;
        }

        $sampled = [];
        $step = $total / $maxSamples;
        for ($i = 0; $i < $maxSamples; $i++) {
            $sampled[] = $segments[(int) floor($i * $step)];
        }
        return $sampled;
    }

    /**
     * Discover candidate URLs concurrently across up to 24 strategic anchors (web + scholarly)
     */
    private function discoverCandidateUrlsConcurrently(array $segments): array
    {
        $anchors = $this->sampleSegments($segments, 24);
        $batches = array_chunk($anchors, 8);

        $urlsDiscovered = [];
        $seenUrls = [];

        foreach ($batches as $batchIdx => $batch) {
            // Mix unquoted (high recall for paraphrases/minor edits) with exact phrase queries
            $useExactQuotes = ($batchIdx % 2 === 1);
            $batchResults = $this->runConcurrentSearchBatch($batch, $useExactQuotes);

            foreach ($batchResults as $results) {
                foreach ($results as $res) {
                    $url = trim((string) ($res['url'] ?? ''));
                    if ($url !== '' && !isset($seenUrls[$url])) {
                        $seenUrls[$url] = true;
                        $urlsDiscovered[] = $res;
                    }
                }
            }

            if (count($urlsDiscovered) >= 24) {
                break;
            }
        }

        // Also run a fast concurrent OpenAlex scholarly batch on 4 representative anchors for academic coverage
        $academicAnchors = $this->sampleSegments($segments, 4);
        $academicResults = $this->searchOpenAlexBatch($academicAnchors);
        foreach ($academicResults as $res) {
            $url = trim((string) ($res['url'] ?? ''));
            if ($url !== '' && !isset($seenUrls[$url])) {
                $seenUrls[$url] = true;
                $urlsDiscovered[] = $res;
            }
        }

        return $urlsDiscovered;
    }

    /**
     * Extract a strong 10-14 word search query from a segment (prefers middle window on long sentences)
     */
    private function extractAnchorQuery(string $text, bool $useMiddleWindow = false): string
    {
        $cleanQuery = trim((string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text));
        $words = preg_split('/\s+/u', $cleanQuery, -1, PREG_SPLIT_NO_EMPTY);
        $count = count($words);

        if ($count < 4) {
            return '';
        }

        if ($useMiddleWindow && $count > 18) {
            $start = (int) floor(($count - 12) / 2);
            return implode(' ', array_slice($words, $start, 12));
        }

        return implode(' ', array_slice($words, 0, min(12, $count)));
    }

    /**
     * Run a batch of search queries concurrently using Http::pool() (Serper -> Tavily -> OpenAlex fallback)
     */
    private function runConcurrentSearchBatch(array $segments, bool $useExactQuotes = false): array
    {
        $queries = [];
        foreach ($segments as $idx => $seg) {
            $q = $this->extractAnchorQuery($seg['text'], ($idx % 2 === 1));
            if ($q !== '') {
                $queries[$idx] = $q;
            }
        }

        if (empty($queries)) {
            return [];
        }

        $resultsByIdx = [];
        $serperKey = config('services.serper.api_key') ?? env('SERPER_API_KEY');
        $tavilyKey = config('services.tavily.api_key') ?? env('TAVILY_API_KEY');

        // 1. Concurrent Serper Google Search API
        if (!empty($serperKey)) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($queries, $serperKey, $useExactQuotes) {
                    $reqs = [];
                    foreach ($queries as $idx => $q) {
                        $reqs[] = $pool->as((string) $idx)
                            ->timeout(10)
                            ->withHeaders([
                                'X-API-KEY' => $serperKey,
                                'Content-Type' => 'application/json',
                            ])
                            ->post('https://google.serper.dev/search', [
                                'q' => $useExactQuotes ? '"' . $q . '"' : $q,
                                'num' => 4,
                            ]);
                    }
                    return $reqs;
                });

                foreach ($responses as $key => $res) {
                    $idx = (int) $key;
                    if ($res instanceof Throwable || !method_exists($res, 'successful')) {
                        continue;
                    }
                    if ($res->successful()) {
                        $organic = $res->json('organic') ?? [];
                        if (!empty($organic)) {
                            $resultsByIdx[$idx] = array_map(fn($o) => [
                                'title' => $o['title'] ?? 'Web Source',
                                'url' => $o['link'] ?? '',
                                'content' => $o['snippet'] ?? '',
                                'type' => 'google_web',
                            ], $organic);
                        }
                    }
                }
            } catch (Throwable $e) {
                Log::debug('Serper concurrent batch error: ' . $e->getMessage());
            }
        }

        // 2. Concurrent Tavily Search API for any queries that got 0 Serper results
        $remaining = array_diff_key($queries, $resultsByIdx);
        if (!empty($remaining) && !empty($tavilyKey)) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($remaining, $tavilyKey) {
                    $reqs = [];
                    foreach ($remaining as $idx => $q) {
                        $reqs[] = $pool->as((string) $idx)
                            ->timeout(8)
                            ->withHeaders(['Content-Type' => 'application/json'])
                            ->post('https://api.tavily.com/search', [
                                'api_key' => $tavilyKey,
                                'query' => $q,
                                'search_depth' => 'basic',
                                'max_results' => 3,
                            ]);
                    }
                    return $reqs;
                });

                foreach ($responses as $key => $res) {
                    $idx = (int) $key;
                    if ($res instanceof Throwable || !method_exists($res, 'successful')) {
                        continue;
                    }
                    if ($res->successful()) {
                        $items = $res->json('results') ?? [];
                        if (!empty($items)) {
                            $resultsByIdx[$idx] = array_map(fn($r) => [
                                'title' => $r['title'] ?? 'Web Source',
                                'url' => $r['url'] ?? '',
                                'content' => $r['content'] ?? '',
                                'type' => 'tavily_web',
                            ], $items);
                        }
                    }
                }
            } catch (Throwable $e) {
                Log::debug('Tavily concurrent batch error: ' . $e->getMessage());
            }
        }

        return $resultsByIdx;
    }

    /**
     * Query OpenAlex scholarly API concurrently and reconstruct full abstracts from abstract_inverted_index
     */
    private function searchOpenAlexBatch(array $segments): array
    {
        $queries = [];
        foreach ($segments as $idx => $seg) {
            $q = $this->extractAnchorQuery($seg['text'], false);
            if ($q !== '') {
                $queries[$idx] = $q;
            }
        }

        if (empty($queries)) {
            return [];
        }

        $results = [];
        try {
            $responses = Http::pool(function (Pool $pool) use ($queries) {
                $reqs = [];
                foreach ($queries as $idx => $q) {
                    $reqs[] = $pool->as((string) $idx)
                        ->timeout(6)
                        ->get('https://api.openalex.org/works', [
                            'search' => $q,
                            'per_page' => 3,
                            'select' => 'id,doi,display_name,primary_location,abstract_inverted_index',
                        ]);
                }
                return $reqs;
            });

            foreach ($responses as $res) {
                if ($res instanceof Throwable || !method_exists($res, 'successful') || !$res->successful()) {
                    continue;
                }
                $items = $res->json('results') ?? [];
                foreach ($items as $w) {
                    $url = $w['doi'] ?? ($w['primary_location']['landing_page_url'] ?? '');
                    if (empty($url)) {
                        continue;
                    }
                    $abstract = $this->reconstructOpenAlexAbstract($w['abstract_inverted_index'] ?? null);
                    $content = trim(($w['display_name'] ?? '') . "\n" . $abstract);

                    $results[] = [
                        'title' => $w['display_name'] ?? 'Scholarly Publication',
                        'url' => $url,
                        'content' => $content,
                        'type' => 'academic',
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::debug('OpenAlex scholarly batch error: ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Reconstruct plain text abstract from OpenAlex inverted index map
     */
    private function reconstructOpenAlexAbstract(?array $invertedIndex): string
    {
        if (empty($invertedIndex)) {
            return '';
        }

        $positions = [];
        foreach ($invertedIndex as $word => $indices) {
            if (!is_array($indices)) {
                continue;
            }
            foreach ($indices as $pos) {
                $positions[(int) $pos] = $word;
            }
        }

        ksort($positions);
        return implode(' ', $positions);
    }

    /**
     * Compute string similarity percentage
     */
    public function computeStringSimilarity(string $str1, string $str2): float
    {
        $s1 = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $str1)));
        $s2 = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $str2)));

        if ($s1 === '' || $s2 === '') {
            return 0.0;
        }

        if ($s1 === $s2 || mb_strpos($s2, $s1) !== false || mb_strpos($s1, $s2) !== false) {
            return 100.0;
        }

        similar_text($s1, $s2, $percent);
        return (float) $percent;
    }

    /**
     * Calculate net non-overlapping similarity percentage across the manuscript
     */
    public function calculateNetSimilarity(string $fullText, array $matches, PlagiarismScan $scan): float
    {
        return $this->calculateDetailedBreakdown($fullText, $matches, $scan)['similarity_percentage'];
    }

    /**
     * Calculate net similarity AND Copyleaks-style category breakdown while honoring all dynamic exclusion filters
     */
    public function calculateDetailedBreakdown(string $fullText, array $matches, PlagiarismScan $scan): array
    {
        $totalWords = max(1, count(preg_split('/\s+/u', trim($fullText), -1, PREG_SPLIT_NO_EMPTY)));
        $excludedDomains = is_array($scan->excluded_domains)
            ? array_map('strtolower', $scan->excluded_domains)
            : [];

        $excludeReferences = (bool) ($scan->exclude_references ?? false);
        $excludeQuotes = (bool) ($scan->exclude_quotes ?? false);
        $excludeCitations = (bool) ($scan->exclude_citations ?? false);
        $minWordsThreshold = (int) ($scan->min_words_threshold ?? 0);
        $enforceMinWords = $minWordsThreshold > 0 && ($scan->exclude_small_matches ?? true);

        $bibliographyOffset = null;
        if ($excludeReferences) {
            $prep = $this->preprocessor->preprocess($fullText, false, true, 1, false);
            $bibliographyOffset = $prep['bibliography_offset'];
        }

        $activeRanges = [];
        $categoryRanges = [
            'identical' => [],
            'minor_changes' => [],
            'paraphrased' => [],
        ];
        $activeMatchIds = [];
        $filteredOutMatchIds = [];

        foreach ($matches as $match) {
            $id = $match instanceof PlagiarismMatch ? $match->id : ($match['id'] ?? null);
            $isExcluded = $match instanceof PlagiarismMatch ? $match->is_excluded : (!empty($match['is_excluded']));

            if ($isExcluded) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            $domain = strtolower($match instanceof PlagiarismMatch ? ($match->source_domain ?? '') : ($match['source_domain'] ?? ''));
            if ($domain !== '' && in_array($domain, $excludedDomains, true)) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            $start = (int) ($match instanceof PlagiarismMatch ? $match->start_offset : $match['start_offset']);
            $end = (int) ($match instanceof PlagiarismMatch ? $match->end_offset : $match['end_offset']);
            $snippet = trim(mb_substr($fullText, $start, max(0, $end - $start)));
            $snippetWords = $snippet !== '' ? count(preg_split('/\s+/u', $snippet, -1, PREG_SPLIT_NO_EMPTY)) : 0;

            // Dynamic exclusion checks
            if ($excludeReferences && $bibliographyOffset !== null && $start >= $bibliographyOffset) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            if ($excludeQuotes && $this->looksLikeQuote($snippet)) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            if ($excludeCitations && $this->looksLikeCitation($snippet)) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            if ($enforceMinWords && $snippetWords > 0 && $snippetWords < $minWordsThreshold) {
                if ($id !== null) {
                    $filteredOutMatchIds[] = $id;
                }
                continue;
            }

            if ($id !== null) {
                $activeMatchIds[] = $id;
            }

            $cat = $match instanceof PlagiarismMatch
                ? ($match->match_category ?: 'identical')
                : ($match['match_category'] ?? 'identical');
            if (!isset($categoryRanges[$cat])) {
                $cat = 'identical';
            }

            $activeRanges[] = [$start, $end];
            $categoryRanges[$cat][] = [$start, $end];
        }

        $matchedWordsCount = $this->countWordsInMergedRanges($fullText, $activeRanges);
        $totalPct = round(min(100.0, max(0.0, ($matchedWordsCount / $totalWords) * 100.0)), 1);

        $idWords = $this->countWordsInMergedRanges($fullText, $categoryRanges['identical']);
        $minorWords = $this->countWordsInMergedRanges($fullText, $categoryRanges['minor_changes']);
        $paraWords = $this->countWordsInMergedRanges($fullText, $categoryRanges['paraphrased']);

        // Normalize category percentages so they sum cleanly to totalPct
        $rawCatSum = $idWords + $minorWords + $paraWords;
        if ($rawCatSum > 0 && $totalPct > 0) {
            $identicalPct = round(($idWords / $rawCatSum) * $totalPct, 1);
            $minorPct = round(($minorWords / $rawCatSum) * $totalPct, 1);
            $paraphrasedPct = round(max(0.0, $totalPct - $identicalPct - $minorPct), 1);
        } else {
            $identicalPct = 0.0;
            $minorPct = 0.0;
            $paraphrasedPct = 0.0;
        }

        return [
            'similarity_percentage' => $totalPct,
            'identical_percentage' => $identicalPct,
            'minor_changes_percentage' => $minorPct,
            'paraphrased_percentage' => $paraphrasedPct,
            'original_percentage' => round(max(0.0, 100.0 - $totalPct), 1),
            'matched_word_count' => $matchedWordsCount,
            'total_word_count' => $totalWords,
            'active_match_ids' => $activeMatchIds,
            'filtered_out_match_ids' => $filteredOutMatchIds,
        ];
    }

    private function countWordsInMergedRanges(string $fullText, array $ranges): int
    {
        if (empty($ranges)) {
            return 0;
        }

        usort($ranges, fn($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        $current = $ranges[0];

        for ($i = 1; $i < count($ranges); $i++) {
            $next = $ranges[$i];
            if ($next[0] <= $current[1]) {
                $current[1] = max($current[1], $next[1]);
            } else {
                $merged[] = $current;
                $current = $next;
            }
        }
        $merged[] = $current;

        $count = 0;
        foreach ($merged as $range) {
            $chunk = mb_substr($fullText, $range[0], max(0, $range[1] - $range[0]));
            $count += count(preg_split('/\s+/u', trim($chunk), -1, PREG_SPLIT_NO_EMPTY));
        }
        return $count;
    }

    private function looksLikeQuote(string $text): bool
    {
        if (mb_strlen($text) < 4) {
            return false;
        }
        $starts = in_array(mb_substr($text, 0, 1), ['"', '“', '«', "'", '‘'], true);
        $ends = in_array(mb_substr($text, -1, 1), ['"', '”', '»', "'", '’', '.', ';'], true);
        return $starts && $ends;
    }

    private function looksLikeCitation(string $text): bool
    {
        return (bool) preg_match('/^\([A-Z][a-zA-Z\s\.,&]+,\s*\d{4}[a-z]?(?::\s*\d+(?:-\d+)?)?\)$/u', $text);
    }

    /**
     * Compile structured summary metadata including grouped sources, match tiers, and section-level AI analysis
     */
    private function compileSummaryMetadata(
        array $matches,
        array $aiAnalysis,
        array $breakdown,
        int $totalWords,
        ?int $bibliographyOffset = null
    ): array {
        $sourcesByUrl = [];

        foreach ($matches as $match) {
            $url = $match->source_url ?: ($match->source_domain ?? 'web-source');
            $domain = $match->source_domain ?? 'Web Source';
            $cat = $match->match_category ?: 'identical';
            $wc = $match->effective_word_count;

            if (!isset($sourcesByUrl[$url])) {
                $sourcesByUrl[$url] = [
                    'url' => $match->source_url,
                    'domain' => $domain,
                    'title' => $match->source_title ?? $domain,
                    'type' => $match->match_type ?? 'web',
                    'match_count' => 0,
                    'matched_words' => 0,
                    'highest_similarity' => 0.0,
                    'match_ids' => [],
                    'categories' => [
                        'identical' => 0,
                        'minor_changes' => 0,
                        'paraphrased' => 0,
                    ],
                ];
            }

            $sourcesByUrl[$url]['match_count']++;
            $sourcesByUrl[$url]['matched_words'] += $wc;
            $sourcesByUrl[$url]['highest_similarity'] = max($sourcesByUrl[$url]['highest_similarity'], (float) $match->similarity_score);
            $sourcesByUrl[$url]['match_ids'][] = $match->id;
            if (isset($sourcesByUrl[$url]['categories'][$cat])) {
                $sourcesByUrl[$url]['categories'][$cat]++;
            }
        }

        foreach ($sourcesByUrl as &$src) {
            $src['document_share'] = round(min(100.0, ($src['matched_words'] / max(1, $totalWords)) * 100.0), 1);
        }
        unset($src);

        usort($sourcesByUrl, fn($a, $b) => $b['matched_words'] <=> $a['matched_words']);

        return [
            'total_sources' => count($sourcesByUrl),
            'top_sources' => array_values(array_slice($sourcesByUrl, 0, 20)),
            'total_matches_flagged' => count($matches),
            'match_breakdown' => [
                'identical_percentage' => $breakdown['identical_percentage'],
                'minor_changes_percentage' => $breakdown['minor_changes_percentage'],
                'paraphrased_percentage' => $breakdown['paraphrased_percentage'],
                'original_percentage' => $breakdown['original_percentage'],
                'matched_word_count' => $breakdown['matched_word_count'],
            ],
            'bibliography_offset' => $bibliographyOffset,
            'ai_analysis' => $aiAnalysis,
            'word_count' => $totalWords,
            'scanned_at' => now()->toIso8601String(),
        ];
    }
}
