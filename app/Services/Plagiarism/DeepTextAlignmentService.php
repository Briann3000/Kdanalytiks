<?php

namespace App\Services\Plagiarism;

class DeepTextAlignmentService
{
    private const STOP_WORDS = [
        'the', 'and', 'for', 'that', 'this', 'with', 'from', 'are', 'was', 'were',
        'been', 'have', 'has', 'had', 'not', 'but', 'what', 'all', 'when', 'where',
        'who', 'which', 'their', 'there', 'they', 'them', 'these', 'those', 'into',
        'about', 'than', 'then', 'also', 'such', 'more', 'most', 'some', 'only',
        'over', 'under', 'between', 'through', 'during', 'before', 'after', 'can',
        'could', 'would', 'should', 'will', 'may', 'might', 'must', 'its', 'our',
        'your', 'his', 'her', 'one', 'two', 'other', 'each', 'many', 'much', 'very',
    ];

    /**
     * Perform deep text-to-document alignment between a manuscript segment and a fetched source document.
     * Classifies matches into: identical, minor_changes, or paraphrased.
     */
    public function alignSegmentAgainstDocument(array $segment, string $sourceDocText, int $minMatchWords = 6): ?array
    {
        $segText = $segment['text'] ?? '';
        $cleanSeg = $this->normalizeText($segText);
        $cleanDoc = $this->normalizeText($sourceDocText);

        if ($cleanSeg === '' || $cleanDoc === '') {
            return null;
        }

        // 1. Direct exact / verbatim substring match
        if (mb_strpos($cleanDoc, $cleanSeg) !== false) {
            return [
                'similarity_score' => 100.0,
                'matched_snippet' => mb_substr($segText, 0, 500),
                'match_type' => 'exact',
                'match_category' => 'identical',
            ];
        }

        $segWords = preg_split('/\s+/u', $cleanSeg, -1, PREG_SPLIT_NO_EMPTY);
        $totalSegWords = count($segWords);

        if ($totalSegWords < $minMatchWords) {
            return null;
        }

        // 2. Rolling 5-word shingle overlap across the ENTIRE source document (catches verbatim & minor edits)
        $shingleSize = min(5, $totalSegWords);
        $matchedShingles = 0;
        $totalShingles = 0;
        $bestMatchPos = null;

        for ($i = 0; $i <= $totalSegWords - $shingleSize; $i++) {
            $shingle = implode(' ', array_slice($segWords, $i, $shingleSize));
            $totalShingles++;

            $pos = mb_strpos($cleanDoc, $shingle);
            if ($pos !== false) {
                $matchedShingles++;
                if ($bestMatchPos === null) {
                    $bestMatchPos = $pos;
                }
            }
        }

        if ($totalShingles > 0) {
            $shingleRatio = $matchedShingles / $totalShingles;
            if ($shingleRatio >= 0.30) {
                $score = round(min(100.0, max(45.0, $shingleRatio * 100.0)), 1);
                $category = $shingleRatio >= 0.80 ? 'identical' : 'minor_changes';
                $snippet = $this->extractBestSnippet($sourceDocText, $cleanDoc, $bestMatchPos, $segText);

                return [
                    'similarity_score' => $score,
                    'matched_snippet' => $snippet,
                    'match_type' => $category === 'identical' ? 'exact' : 'shingle_overlap',
                    'match_category' => $category,
                ];
            }
        }

        // 3. Sliding-window content-word Jaccard / overlap across the ENTIRE source document (catches paraphrasing)
        $segContentWords = $this->extractContentWords($segWords);
        if (count($segContentWords) >= 4) {
            $docWords = preg_split('/\s+/u', $cleanDoc, -1, PREG_SPLIT_NO_EMPTY);
            $docWordCount = count($docWords);
            $windowSize = max($totalSegWords, 12);
            $step = max(4, (int) floor($windowSize / 3));

            $bestOverlap = 0.0;
            $bestWindowStartWord = 0;
            $segSet = array_flip($segContentWords);
            $segSetCount = count($segSet);

            // Cap scanned document words at 12,000 for speed
            $scanLimit = min($docWordCount, 12000);
            for ($w = 0; $w < $scanLimit; $w += $step) {
                $slice = array_slice($docWords, $w, $windowSize);
                if (count($slice) < 5) {
                    break;
                }
                $windowContent = $this->extractContentWords($slice);
                if (empty($windowContent)) {
                    continue;
                }

                $windowSet = array_flip($windowContent);
                $intersection = count(array_intersect_key($segSet, $windowSet));
                $coverage = $intersection / max(1, $segSetCount);
                $jaccard = $intersection / max(1, ($segSetCount + count($windowSet) - $intersection));

                // Combined paraphrase overlap score (requires >= 4 shared meaningful content terms)
                if ($intersection >= 4) {
                    $combined = ($coverage * 0.65) + ($jaccard * 0.35);
                    if ($combined > $bestOverlap) {
                        $bestOverlap = $combined;
                        $bestWindowStartWord = $w;
                    }
                }
            }

            if ($bestOverlap >= 0.42) {
                $score = round(min(84.0, max(42.0, $bestOverlap * 100.0)), 1);
                $category = $score >= 68.0 ? 'minor_changes' : 'paraphrased';
                $matchedWindowText = implode(' ', array_slice($docWords, $bestWindowStartWord, min(45, $windowSize + 10)));

                return [
                    'similarity_score' => $score,
                    'matched_snippet' => mb_substr($matchedWindowText, 0, 420),
                    'match_type' => 'paraphrase_window',
                    'match_category' => $category,
                ];
            }
        }

        return null;
    }

    /**
     * Classify a direct snippet similarity score into Copyleaks-style categories
     */
    public function classifyScore(float $score, string $original, string $matched): string
    {
        $n1 = $this->normalizeText($original);
        $n2 = $this->normalizeText($matched);

        if ($n1 === $n2 || ($n1 !== '' && mb_strpos($n2, $n1) !== false) || $score >= 85.0) {
            return 'identical';
        }
        if ($score >= 60.0) {
            return 'minor_changes';
        }
        return 'paraphrased';
    }

    private function normalizeText(string $text): string
    {
        $lower = mb_strtolower($text);
        $noPunct = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $lower);
        return trim(preg_replace('/\s+/u', ' ', (string) $noPunct));
    }

    private function extractContentWords(array $words): array
    {
        static $stopFlip = null;
        if ($stopFlip === null) {
            $stopFlip = array_flip(self::STOP_WORDS);
        }

        $content = [];
        foreach ($words as $w) {
            if (mb_strlen($w) >= 4 && !isset($stopFlip[$w])) {
                $content[] = $w;
            }
        }
        return array_values(array_unique($content));
    }

    private function extractBestSnippet(string $rawDoc, string $cleanDoc, ?int $cleanPos, string $fallback): string
    {
        if ($cleanPos === null) {
            return mb_substr($fallback, 0, 350);
        }
        $ratio = mb_strlen($cleanDoc) > 0 ? ($cleanPos / mb_strlen($cleanDoc)) : 0;
        $approxRawPos = max(0, (int) floor($ratio * mb_strlen($rawDoc)) - 40);
        return trim(mb_substr($rawDoc, $approxRawPos, 380));
    }
}
