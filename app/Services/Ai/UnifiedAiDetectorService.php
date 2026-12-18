<?php

namespace App\Services\Ai;

use App\Services\GroqStreamingClient;
use Illuminate\Support\Facades\Log;
use Throwable;

class UnifiedAiDetectorService
{
    private const FLAGGED_AI_MARKERS = [
        'delve',
        'delves',
        'delving',
        'testament',
        'tapestry',
        'pivotal',
        'furthermore',
        'moreover',
        'demystify',
        'showcase',
        'showcasing',
        'revolutionary',
        'groundbreaking',
        'beacon',
        'utilize',
        'optimize',
        'optimizing',
        'interdisciplinary',
        'holistic',
        'robust',
        'plethora',
        'myriad',
        'paramount',
        'underscore',
        'underscores',
        'underscoring',
        'stark',
        'realm',
        'fostering',
        'navigating',
        'shed light',
        'beacon of',
        'in summary',
        'in conclusion',
        'it is crucial',
        'it is important to note',
        'it is worth noting',
        'plays a vital role',
        'plays a pivotal role',
        'plays a crucial role',
        'serves as a testament',
        'ever-evolving',
        'multifaceted',
        'nuanced understanding',
        'comprehensive overview',
        'intricate interplay',
        'broader landscape',
    ];

    public function __construct(
        private readonly ?GroqStreamingClient $groqStreamingClient = null
    ) {
    }

    /**
     * Comprehensive full-document & section-level AI probability analysis
     */
    public function analyze(string $text, ?int $bibliographyOffset = null): array
    {
        $cleanText = trim($text);
        if (empty($cleanText)) {
            return $this->emptyResult('Please provide text to analyze.');
        }

        // Tokenize words
        $wordsOnly = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($cleanText));
        $words = preg_split('/\s+/u', trim($wordsOnly), -1, PREG_SPLIT_NO_EMPTY);
        $totalWordsCount = count($words);

        if ($totalWordsCount < 15) {
            return $this->emptyResult('Text is too short for reliable statistical AI pattern detection.');
        }

        // 1. Global Moving-Average Lexical Diversity (MATTR) to prevent length bias on long papers
        $perplexityScore = $this->computeMattrPerplexity($words);

        // 2. Global Burstiness & Sentence Breakdown
        [$burstinessScore, $sentenceBreakdown] = $this->computeBurstiness($cleanText);

        // 3. Global Formulaic Marker Density
        [$foundFlags, $totalMarkerHits] = $this->detectAiMarkers($cleanText);

        // 4. Build Exact-Offset Document Chunks (Paragraph/Window Level)
        $rawChunks = $this->buildTextChunks($text, $bibliographyOffset);

        // 5. Score Each Chunk Heuristically
        $scoredChunks = [];
        foreach ($rawChunks as $idx => $chunk) {
            $stats = $this->scoreChunkHeuristics($chunk['text']);
            $scoredChunks[] = [
                'index' => $idx + 1,
                'start_offset' => $chunk['start_offset'],
                'end_offset' => $chunk['end_offset'],
                'text' => $chunk['text'],
                'text_preview' => mb_strlen($chunk['text']) > 220
                    ? mb_substr($chunk['text'], 0, 220) . '…'
                    : $chunk['text'],
                'word_count' => $chunk['word_count'],
                'heuristic_ai' => $stats['heuristic_ai'],
                'perplexity' => $stats['perplexity'],
                'burstiness' => $stats['burstiness'],
                'flagged_phrases' => $stats['flagged_phrases'],
                'reason' => $stats['reason'],
                'ai_probability' => $stats['heuristic_ai'],
                'classification' => $this->classifyScore($stats['heuristic_ai']),
            ];
        }

        // 6. Batched LLM Structural Classification across ALL Chunks (not just first 1,500 chars)
        if ($totalWordsCount >= 40 && $this->groqStreamingClient && !empty($scoredChunks)) {
            $llmBlockResults = $this->evaluateChunksWithLlm($scoredChunks);
            foreach ($scoredChunks as &$sc) {
                $id = $sc['index'];
                if (isset($llmBlockResults[$id])) {
                    $llmProb = $llmBlockResults[$id]['ai_probability'];
                    $blended = round(($llmProb * 0.70) + ($sc['heuristic_ai'] * 0.30), 1);
                    $sc['ai_probability'] = min(99.0, max(1.0, $blended));
                    $sc['classification'] = $this->classifyScore($sc['ai_probability']);
                    if (!empty($llmBlockResults[$id]['reason'])) {
                        $sc['reason'] = $llmBlockResults[$id]['reason'];
                    }
                }
            }
            unset($sc);
        }

        // 7. Compute Word-Weighted Overall AI Probability & Composition
        $weightedSum = 0.0;
        $evaluatedWords = 0;
        $aiWordCount = 0;
        $mixedWordCount = 0;
        $humanWordCount = 0;

        $aiSegments = [];
        foreach ($scoredChunks as $sc) {
            $w = max(1, $sc['word_count']);
            $weightedSum += ($sc['ai_probability'] * $w);
            $evaluatedWords += $w;

            if ($sc['classification'] === 'ai_generated') {
                $aiWordCount += $w;
            } elseif ($sc['classification'] === 'mixed') {
                $mixedWordCount += $w;
            } else {
                $humanWordCount += $w;
            }

            // Strip full text body from stored metadata to keep JSON compact
            $aiSegments[] = [
                'index' => $sc['index'],
                'start_offset' => $sc['start_offset'],
                'end_offset' => $sc['end_offset'],
                'text_preview' => $sc['text_preview'],
                'word_count' => $sc['word_count'],
                'ai_probability' => $sc['ai_probability'],
                'classification' => $sc['classification'],
                'perplexity' => $sc['perplexity'],
                'burstiness' => $sc['burstiness'],
                'flagged_phrases' => $sc['flagged_phrases'],
                'reason' => $sc['reason'],
            ];
        }

        $finalAiProbability = $evaluatedWords > 0
            ? round($weightedSum / $evaluatedWords, 1)
            : 0.0;
        $finalAiProbability = min(99.0, max(1.0, $finalAiProbability));
        $humanProbability = round(max(0.0, 100.0 - $finalAiProbability), 1);

        // Risk Level Classification
        $riskLevel = 'Likely Human';
        if ($finalAiProbability >= 70.0) {
            $riskLevel = 'Highly Likely AI';
        } elseif ($finalAiProbability >= 35.0) {
            $riskLevel = 'Mixed / Paraphrased AI';
        }

        // Recommendations
        $recs = [];
        if ($burstinessScore < 45.0) {
            $recs[] = 'Sentence lengths are uniform. Mix shorter direct sentences with longer analytical ones to improve natural cadence.';
        }
        if ($perplexityScore < 50.0) {
            $recs[] = 'Vocabulary structure is highly predictable. Vary phrasing and incorporate specific empirical terminology.';
        }
        if (count($foundFlags) > 0) {
            $flagList = collect($foundFlags)->pluck('word')->take(5)->implode(', ');
            $recs[] = "Reduce formulaic transition phrases: {$flagList}.";
        }
        $flaggedBlockCount = count(array_filter($aiSegments, fn($s) => $s['classification'] !== 'human'));
        if ($flaggedBlockCount > 0) {
            $recs[] = "{$flaggedBlockCount} of " . count($aiSegments) . " document sections showed elevated automated-writing patterns. Review the highlighted passages.";
        }
        if ($finalAiProbability < 35.0) {
            $recs[] = 'Text displays natural pacing, varied sentence structure, and organic phrasing.';
        }

        return [
            'aiProbability' => $finalAiProbability,
            'humanProbability' => $humanProbability,
            'perplexity' => $perplexityScore,
            'burstiness' => $burstinessScore,
            'flaggedWords' => $foundFlags,
            'riskLevel' => $riskLevel,
            'recommendations' => $recs,
            'sentenceBreakdown' => $sentenceBreakdown,
            'aiSegments' => $aiSegments,
            'aiWordCount' => $aiWordCount,
            'mixedWordCount' => $mixedWordCount,
            'humanWordCount' => $humanWordCount,
            'totalEvaluatedWords' => $evaluatedWords,
        ];
    }

    /**
     * Build paragraph/window chunks with exact multibyte character offsets in the raw text
     */
    public function buildTextChunks(string $rawText, ?int $bibliographyOffset = null): array
    {
        $effectiveLength = $bibliographyOffset !== null
            ? min(mb_strlen($rawText), max(0, $bibliographyOffset))
            : mb_strlen($rawText);

        $bodyText = mb_substr($rawText, 0, $effectiveLength);
        if (trim($bodyText) === '') {
            $bodyText = $rawText;
        }

        $parts = preg_split('/(\r\n\s*\r\n|\n\s*\n|\r\s*\r)/u', $bodyText, -1, PREG_SPLIT_DELIM_CAPTURE);
        $paragraphs = [];
        $cursor = 0;

        foreach ($parts as $part) {
            $partLen = mb_strlen($part);
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $leadingPos = mb_strpos($part, $trimmed);
                $start = $cursor + ($leadingPos !== false ? $leadingPos : 0);
                $end = $start + mb_strlen($trimmed);
                $wc = count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY));

                if ($wc >= 8) {
                    $paragraphs[] = [
                        'text' => $trimmed,
                        'start_offset' => $start,
                        'end_offset' => $end,
                        'word_count' => $wc,
                    ];
                }
            }
            $cursor += $partLen;
        }

        // Fallback if document had no double newlines or only short paragraphs
        if (empty($paragraphs)) {
            $trimmed = trim($bodyText);
            $start = mb_strpos($bodyText, $trimmed) ?: 0;
            $wc = count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY));
            return [[
                'text' => $trimmed,
                'start_offset' => $start,
                'end_offset' => $start + mb_strlen($trimmed),
                'word_count' => $wc,
            ]];
        }

        // Merge tiny consecutive paragraphs (< 65 words) into cohesive blocks up to ~220 words,
        // and split oversized paragraphs (> 320 words) at sentence boundaries
        $chunks = [];
        $buffer = null;

        foreach ($paragraphs as $para) {
            if ($para['word_count'] > 320) {
                if ($buffer !== null) {
                    $chunks[] = $buffer;
                    $buffer = null;
                }
                foreach ($this->splitLargeParagraph($para, $rawText) as $sub) {
                    $chunks[] = $sub;
                }
                continue;
            }

            if ($buffer === null) {
                $buffer = $para;
            } elseif ($buffer['word_count'] < 35 && ($buffer['word_count'] + $para['word_count']) <= 240) {
                $combinedEnd = $para['end_offset'];
                $combinedText = mb_substr($rawText, $buffer['start_offset'], $combinedEnd - $buffer['start_offset']);
                $buffer = [
                    'text' => trim($combinedText),
                    'start_offset' => $buffer['start_offset'],
                    'end_offset' => $combinedEnd,
                    'word_count' => $buffer['word_count'] + $para['word_count'],
                ];
            } else {
                $chunks[] = $buffer;
                $buffer = $para;
            }
        }

        if ($buffer !== null) {
            $chunks[] = $buffer;
        }

        return $chunks;
    }

    /**
     * Split a very long single paragraph (> 320 words) at sentence boundaries preserving offsets
     */
    private function splitLargeParagraph(array $para, string $rawText): array
    {
        $text = $para['text'];
        $baseOffset = $para['start_offset'];
        $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"“])/u', $text) ?: [$text];

        $result = [];
        $subStart = $baseOffset;
        $subEnd = $baseOffset;
        $subWords = 0;
        $searchCursor = 0;

        foreach ($sentences as $sent) {
            $sentTrim = trim($sent);
            if ($sentTrim === '') {
                continue;
            }
            $pos = mb_strpos($text, $sentTrim, $searchCursor);
            if ($pos === false) {
                $pos = $searchCursor;
            }
            $sStart = $baseOffset + $pos;
            $sEnd = $sStart + mb_strlen($sentTrim);
            $searchCursor = $pos + mb_strlen($sentTrim);
            $w = count(preg_split('/\s+/u', $sentTrim, -1, PREG_SPLIT_NO_EMPTY));

            if ($subWords === 0) {
                $subStart = $sStart;
                $subEnd = $sEnd;
                $subWords = $w;
            } elseif (($subWords + $w) <= 220) {
                $subEnd = $sEnd;
                $subWords += $w;
            } else {
                $result[] = [
                    'text' => trim(mb_substr($rawText, $subStart, $subEnd - $subStart)),
                    'start_offset' => $subStart,
                    'end_offset' => $subEnd,
                    'word_count' => $subWords,
                ];
                $subStart = $sStart;
                $subEnd = $sEnd;
                $subWords = $w;
            }
        }

        if ($subWords > 0) {
            $result[] = [
                'text' => trim(mb_substr($rawText, $subStart, $subEnd - $subStart)),
                'start_offset' => $subStart,
                'end_offset' => $subEnd,
                'word_count' => $subWords,
            ];
        }

        return !empty($result) ? $result : [$para];
    }

    /**
     * Compute statistical AI heuristics for a single text block
     */
    private function scoreChunkHeuristics(string $chunkText): array
    {
        $wordsOnly = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($chunkText));
        $words = preg_split('/\s+/u', trim($wordsOnly), -1, PREG_SPLIT_NO_EMPTY);
        $totalWords = max(1, count($words));

        $perplexity = $this->computeMattrPerplexity($words);
        [$burstiness] = $this->computeBurstiness($chunkText);
        [$foundFlags, $totalMarkerHits] = $this->detectAiMarkers($chunkText);

        $markerDensityPer100 = ($totalMarkerHits / $totalWords) * 100.0;

        // Mild discount for natural casual contractions (never penalizes absence in formal academic writing)
        preg_match_all("/\b[a-z]+'(?:t|ll|re|ve|d|m|s)\b/i", $chunkText, $contractions);
        $contractionDiscount = min(18.0, count($contractions[0]) * 4.0);

        $heuristicAi = 0.0;
        $reasons = [];

        if ($burstiness < 30.0) {
            $heuristicAi += 42.0;
            $reasons[] = 'very uniform sentence lengths';
        } elseif ($burstiness < 50.0) {
            $heuristicAi += 28.0;
            $reasons[] = 'low sentence length variation';
        } elseif ($burstiness < 68.0) {
            $heuristicAi += 14.0;
        }

        if ($perplexity < 45.0) {
            $heuristicAi += 34.0;
            $reasons[] = 'highly predictable vocabulary';
        } elseif ($perplexity < 60.0) {
            $heuristicAi += 18.0;
            $reasons[] = 'moderate lexical repetition';
        }

        if ($markerDensityPer100 >= 2.0) {
            $heuristicAi += 35.0;
            $reasons[] = 'high density of formulaic AI transitions';
        } elseif ($markerDensityPer100 >= 1.0) {
            $heuristicAi += 24.0;
            $reasons[] = 'frequent formulaic transitions';
        } elseif ($totalMarkerHits > 0) {
            $heuristicAi += 12.0;
            $reasons[] = 'contains common synthetic phrasing';
        }

        $heuristicAi -= $contractionDiscount;
        $score = min(99.0, max(1.0, round($heuristicAi, 1)));

        $flaggedPhrases = array_values(array_map(fn($f) => $f['word'], array_slice($foundFlags, 0, 5)));
        $reasonText = !empty($reasons)
            ? ucfirst(implode(', ', $reasons)) . (!empty($flaggedPhrases) ? ' (' . implode(', ', array_slice($flaggedPhrases, 0, 3)) . ').' : '.')
            : 'Natural sentence rhythm and organic vocabulary distribution.';

        return [
            'heuristic_ai' => $score,
            'perplexity' => $perplexity,
            'burstiness' => $burstiness,
            'flagged_phrases' => $flaggedPhrases,
            'reason' => $reasonText,
        ];
    }

    /**
     * Moving-Average Type-Token Ratio (MATTR) so long human papers aren't penalized for length
     */
    private function computeMattrPerplexity(array $words, int $windowSize = 80): float
    {
        $n = count($words);
        if ($n === 0) {
            return 100.0;
        }

        if ($n <= $windowSize) {
            $uniqueRatio = count(array_unique($words)) / $n;
            return min(100.0, max(0.0, round($uniqueRatio * 118, 1)));
        }

        $step = max(1, (int) floor($windowSize / 2));
        $ratios = [];
        for ($i = 0; $i <= $n - $windowSize; $i += $step) {
            $slice = array_slice($words, $i, $windowSize);
            $ratios[] = count(array_unique($slice)) / $windowSize;
        }

        $avgRatio = !empty($ratios) ? (array_sum($ratios) / count($ratios)) : 0.6;
        return min(100.0, max(0.0, round($avgRatio * 118, 1)));
    }

    /**
     * Compute sentence length variation (burstiness) and sentence breakdown
     */
    private function computeBurstiness(string $cleanText): array
    {
        $protectedText = preg_replace('/\b(et\s+al|i\.e|e\.g|vs|cf|ibid|dr|prof|mr|mrs|ms|u\.s|u\.k|fig|vol|no|pp)\./iu', '$1§DOT§', $cleanText);
        $protectedText = preg_replace('/(?<=\d)\.(?=\d)/u', '§DOT§', $protectedText);

        $rawSentences = preg_split('/[.!?]+(?:\s+|$)/u', $protectedText, -1, PREG_SPLIT_NO_EMPTY);
        $sentences = [];
        foreach ($rawSentences as $rawS) {
            $restoredS = trim(str_replace('§DOT§', '.', $rawS));
            if (mb_strlen($restoredS) > 0) {
                $sentences[] = $restoredS;
            }
        }

        $sentenceCount = count($sentences);
        $sentenceLengths = [];
        $sentenceBreakdown = [];

        foreach ($sentences as $idx => $s) {
            $sWords = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY);
            $len = count($sWords);
            if ($len > 0) {
                $sentenceLengths[] = $len;
                $sentenceBreakdown[] = [
                    'index' => $idx + 1,
                    'text' => $s,
                    'word_count' => $len,
                    'is_uniform' => false,
                ];
            }
        }

        $burstinessScore = 50.0;
        if ($sentenceCount > 1) {
            $avgLength = array_sum($sentenceLengths) / $sentenceCount;
            $varianceSum = 0;
            foreach ($sentenceLengths as $len) {
                $varianceSum += pow($len - $avgLength, 2);
            }
            $stdDev = sqrt($varianceSum / ($sentenceCount - 1));
            $burstinessScore = min(100.0, max(0.0, round(($stdDev / max(1, $avgLength)) * 110, 1)));

            foreach ($sentenceBreakdown as &$sb) {
                if (abs($sb['word_count'] - $avgLength) < 3.0) {
                    $sb['is_uniform'] = true;
                }
            }
            unset($sb);
        }

        return [$burstinessScore, $sentenceBreakdown];
    }

    /**
     * Detect formulaic AI phrases and return counts
     */
    private function detectAiMarkers(string $text): array
    {
        $foundFlags = [];
        $lowerText = mb_strtolower($text);
        $totalMarkerHits = 0;

        foreach (self::FLAGGED_AI_MARKERS as $flag) {
            $pattern = '/\b' . preg_quote($flag, '/') . '\b/iu';
            if (preg_match_all($pattern, $lowerText, $matches)) {
                $count = count($matches[0]);
                $totalMarkerHits += $count;
                $foundFlags[] = [
                    'word' => $flag,
                    'count' => $count,
                ];
            }
        }

        usort($foundFlags, fn($a, $b) => $b['count'] <=> $a['count']);
        return [$foundFlags, $totalMarkerHits];
    }

    /**
     * Batched LLM Structural Classifier covering the entire document (up to 24 chunks in batches of 6)
     */
    private function evaluateChunksWithLlm(array $scoredChunks): array
    {
        $results = [];

        // If massive document (> 24 chunks), sample 24 evenly spaced chunks so latency stays bounded
        $chunksToEval = $scoredChunks;
        if (count($chunksToEval) > 24) {
            $sampled = [];
            $step = count($chunksToEval) / 24;
            for ($i = 0; $i < 24; $i++) {
                $sampled[] = $chunksToEval[(int) floor($i * $step)];
            }
            $chunksToEval = $sampled;
        }

        $batches = array_chunk($chunksToEval, 6);

        foreach ($batches as $batch) {
            try {
                $blocksPayload = [];
                foreach ($batch as $item) {
                    $blocksPayload[] = [
                        'id' => $item['index'],
                        'text' => mb_substr($item['text'], 0, 1200),
                    ];
                }

                $prompt = [
                    [
                        'role' => 'system',
                        'content' => "You are a forensic academic writing classifier. Evaluate EACH numbered text block independently for likelihood of being AI-generated (ChatGPT, Claude, Gemini, Llama) vs. human-written academic prose. Distinguish genuine scholarly writing from synthetic LLM prose (overly balanced parallel clauses, generic summary transitions, vague filler, uniform cadence). Return ONLY valid JSON with this exact schema: {\"blocks\": [{\"id\": <int>, \"ai_probability\": <0-100>, \"reason\": \"<concise 10-18 word explanation>\"}]}."
                    ],
                    [
                        'role' => 'user',
                        'content' => "Analyze these blocks:\n\n" . json_encode($blocksPayload, JSON_UNESCAPED_UNICODE),
                    ],
                ];

                $response = $this->groqStreamingClient->streamChatCompletion(
                    $prompt,
                    function () {},
                    config('services.groq.model', 'openai/gpt-oss-120b'),
                    0.0
                );

                $content = $response['content'] ?? '';
                if (preg_match('/\{[\s\S]*\}/', $content, $jsonMatch)) {
                    $decoded = json_decode($jsonMatch[0], true);
                    if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                        foreach ($decoded['blocks'] as $blk) {
                            if (isset($blk['id']) && isset($blk['ai_probability']) && is_numeric($blk['ai_probability'])) {
                                $results[(int) $blk['id']] = [
                                    'ai_probability' => min(100.0, max(0.0, (float) $blk['ai_probability'])),
                                    'reason' => isset($blk['reason']) ? trim((string) $blk['reason']) : '',
                                ];
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                Log::warning('LLM chunked AI detection batch fallback: ' . $e->getMessage());
            }
        }

        return $results;
    }

    private function classifyScore(float $score): string
    {
        if ($score >= 70.0) {
            return 'ai_generated';
        }
        if ($score >= 40.0) {
            return 'mixed';
        }
        return 'human';
    }

    private function emptyResult(string $recommendation): array
    {
        return [
            'aiProbability' => 0.0,
            'humanProbability' => 100.0,
            'perplexity' => 100.0,
            'burstiness' => 100.0,
            'flaggedWords' => [],
            'riskLevel' => 'Likely Human',
            'recommendations' => [$recommendation],
            'sentenceBreakdown' => [],
            'aiSegments' => [],
            'aiWordCount' => 0,
            'mixedWordCount' => 0,
            'humanWordCount' => 0,
            'totalEvaluatedWords' => 0,
        ];
    }
}
