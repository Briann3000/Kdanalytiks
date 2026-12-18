<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Originality Diagnostic Report — {{ $scan->title }}</title>
    <style>
        @page {
            margin: 35px 40px 45px 40px;
        }

        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 10.5px;
            line-height: 1.5;
            color: #1f2937;
        }

        .header {
            border-bottom: 2px solid #e5e7eb;
            padding-bottom: 14px;
            margin-bottom: 18px;
        }

        .brand-title {
            font-size: 18px;
            font-weight: bold;
            color: #111827;
            letter-spacing: -0.4px;
        }

        .report-badge {
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #6b7280;
        }

        .meta-table {
            width: 100%;
            margin-top: 10px;
            border-collapse: collapse;
        }

        .meta-table td {
            padding: 3px 0;
            font-size: 9.5px;
            vertical-align: top;
        }

        .meta-label {
            color: #6b7280;
            font-weight: bold;
            width: 17%;
        }

        .meta-val {
            color: #111827;
            width: 33%;
        }

        .score-num {
            font-size: 22px;
            font-weight: bold;
            color: #111827;
            line-height: 1.1;
        }

        .score-desc {
            font-size: 9.5px;
            font-weight: bold;
            color: #4b5563;
            margin-top: 3px;
        }

        .mini-breakdown {
            margin-top: 8px;
            font-size: 8.5px;
            color: #374151;
            border-top: 1px solid #e5e7eb;
            padding-top: 6px;
        }

        .swatch {
            display: inline-block;
            width: 7px;
            height: 7px;
            margin-right: 3px;
            vertical-align: middle;
        }

        .section-title {
            font-size: 11.5px;
            font-weight: bold;
            color: #111827;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 4px;
            margin-top: 20px;
            margin-bottom: 8px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
        }

        .data-table th {
            background-color: #f3f4f6;
            color: #374151;
            font-weight: bold;
            font-size: 8.5px;
            text-align: left;
            padding: 6px 7px;
            border: 1px solid #e5e7eb;
        }

        .data-table td {
            padding: 5.5px 7px;
            font-size: 9px;
            border: 1px solid #e5e7eb;
            color: #374151;
            vertical-align: top;
        }

        .url-text {
            font-size: 8px;
            color: #2271b1;
            word-break: break-all;
        }

        .pill {
            display: inline-block;
            padding: 1.5px 5px;
            font-size: 8px;
            font-weight: bold;
            border-radius: 3px;
        }

        .pill-ai { background-color: #2271b1; color: #ffffff; }
        .pill-mixed { background-color: #e0f2fe; color: #0369a1; }
        .pill-human { background-color: #ecfdf5; color: #047857; }

        .manuscript-body {
            font-family: 'Times New Roman', Times, serif;
            font-size: 10.5px;
            line-height: 1.65;
            color: #111827;
            text-align: justify;
            white-space: pre-wrap;
            margin-top: 10px;
            padding: 12px;
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
        }

        .hl-identical {
            background-color: #ffe4e6;
            border-bottom: 1.5px solid #e11d48;
            color: #881337;
        }

        .hl-minor_changes {
            background-color: #ffedd5;
            border-bottom: 1.5px solid #ea580c;
            color: #7c2d12;
        }

        .hl-paraphrased {
            background-color: #fef9c3;
            border-bottom: 1.5px solid #ca8a04;
            color: #713f12;
        }

        .hl-ai {
            background-color: #e0f2fe;
            border-bottom: 1px dashed #2271b1;
        }

        .legend-bar {
            font-size: 8.5px;
            color: #4b5563;
            margin-bottom: 6px;
        }

        .footer {
            position: fixed;
            bottom: -20px;
            left: 0;
            right: 0;
            font-size: 8px;
            color: #9ca3af;
            text-align: center;
            border-top: 1px solid #f3f4f6;
            padding-top: 6px;
        }
    </style>
</head>

<body>
    @php
        $breakdownData = $breakdown ?? [
            'similarity_percentage' => $scan->similarity_percentage,
            'identical_percentage' => $scan->similarity_percentage,
            'minor_changes_percentage' => 0.0,
            'paraphrased_percentage' => 0.0,
            'original_percentage' => max(0, 100 - $scan->similarity_percentage),
        ];

        $aiData = $aiAnalysis ?? ($metadata['ai_analysis'] ?? []);
        $aiSegments = $aiData['aiSegments'] ?? [];
        $flaggedAiSegments = array_values(array_filter($aiSegments, fn($s) => ($s['classification'] ?? 'human') !== 'human'));

        $aiEvalWords = max(1, (int) ($aiData['totalEvaluatedWords'] ?? $scan->word_count));
        $aiHighPct = round((($aiData['aiWordCount'] ?? 0) / $aiEvalWords) * 100, 1);
        $aiMixedPct = round((($aiData['mixedWordCount'] ?? 0) / $aiEvalWords) * 100, 1);
        $aiHumanPct = round(max(0, 100 - $aiHighPct - $aiMixedPct), 1);

        // Group active matches by source URL
        $totalDocWords = max(1, (int) $scan->word_count);
        $groupedSources = [];
        foreach ($matches as $m) {
            $key = $m->source_url ?: ($m->source_domain ?: 'source-' . $m->id);
            if (!isset($groupedSources[$key])) {
                $groupedSources[$key] = [
                    'url' => $m->source_url,
                    'domain' => $m->source_domain ?: 'Web Source',
                    'title' => $m->source_title ?: ($m->source_domain ?: 'Identified Source'),
                    'count' => 0,
                    'words' => 0,
                    'identical' => 0,
                    'minor_changes' => 0,
                    'paraphrased' => 0,
                ];
            }
            $groupedSources[$key]['count']++;
            $groupedSources[$key]['words'] += $m->effective_word_count;
            $cat = $m->match_category ?: 'identical';
            if (isset($groupedSources[$key][$cat])) {
                $groupedSources[$key][$cat]++;
            }
        }
        foreach ($groupedSources as &$gs) {
            $gs['share'] = round(min(100.0, ($gs['words'] / $totalDocWords) * 100.0), 1);
        }
        unset($gs);
        usort($groupedSources, fn($a, $b) => $b['words'] <=> $a['words']);

        // Build dual-layer highlighted manuscript using interval sweep
        $fullContent = $scan->content ?? '';
        $contentLen = mb_strlen($fullContent);
        $boundaries = [0, $contentLen];

        foreach ($matches as $m) {
            $s = max(0, min($contentLen, (int) $m->start_offset));
            $e = max($s, min($contentLen, (int) $m->end_offset));
            if ($e > $s) {
                $boundaries[] = $s;
                $boundaries[] = $e;
            }
        }
        foreach ($flaggedAiSegments as $seg) {
            $s = max(0, min($contentLen, (int) ($seg['start_offset'] ?? 0)));
            $e = max($s, min($contentLen, (int) ($seg['end_offset'] ?? 0)));
            if ($e > $s) {
                $boundaries[] = $s;
                $boundaries[] = $e;
            }
        }

        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries);

        $renderedHtml = '';
        for ($i = 0; $i < count($boundaries) - 1; $i++) {
            $segStart = $boundaries[$i];
            $segEnd = $boundaries[$i + 1];
            if ($segEnd <= $segStart) {
                continue;
            }

            $piece = e(mb_substr($fullContent, $segStart, $segEnd - $segStart));
            $coveringMatch = null;
            foreach ($matches as $m) {
                if ($m->start_offset <= $segStart && $m->end_offset >= $segEnd) {
                    if ($coveringMatch === null || $m->similarity_score > $coveringMatch->similarity_score) {
                        $coveringMatch = $m;
                    }
                }
            }

            $coveringAi = false;
            foreach ($flaggedAiSegments as $seg) {
                if (($seg['start_offset'] ?? 0) <= $segStart && ($seg['end_offset'] ?? 0) >= $segEnd) {
                    $coveringAi = true;
                    break;
                }
            }

            if ($coveringMatch !== null) {
                $cat = $coveringMatch->match_category ?: 'identical';
                $piece = '<span class="hl-' . e($cat) . '">' . $piece . '</span>';
            } elseif ($coveringAi) {
                $piece = '<span class="hl-ai">' . $piece . '</span>';
            }

            $renderedHtml .= $piece;
        }
    @endphp

    <!-- Header Block -->
    <div class="header">
        <table style="width: 100%;">
            <tr>
                <td>
                    <div class="brand-title">KDAnalytiks</div>
                    <div class="report-badge">Official Academic Originality &amp; Writing Pattern Certificate</div>
                </td>
                <td style="text-align: right;">
                    <div style="font-size: 9px; color: #6b7280;">Report Reference:
                        <strong>KD-PLG-{{ str_pad($scan->id, 6, '0', STR_PAD_LEFT) }}</strong>
                    </div>
                    <div style="font-size: 9px; color: #6b7280;">Generated: {{ now()->format('M d, Y · H:i T') }}</div>
                </td>
            </tr>
        </table>

        <table class="meta-table">
            <tr>
                <td class="meta-label">Document Title:</td>
                <td class="meta-val"><strong>{{ $scan->title }}</strong></td>
                <td class="meta-label">Total Word Count:</td>
                <td class="meta-val">{{ number_format($scan->word_count) }} Words ({{ number_format($scan->character_count) }} chars)</td>
            </tr>
            <tr>
                <td class="meta-label">Submitted By:</td>
                <td class="meta-val">{{ $scan->user->name ?? 'Researcher' }} ({{ $scan->user->email ?? 'N/A' }})</td>
                <td class="meta-label">Original File:</td>
                <td class="meta-val">{{ $scan->original_filename ?: 'Direct Submission' }}</td>
            </tr>
            <tr>
                <td class="meta-label">Filters Applied:</td>
                <td class="meta-val" colspan="3">
                    {{ $scan->exclude_references ? 'References Excluded' : 'References Included' }} ·
                    {{ $scan->exclude_quotes ? 'Quotes Excluded' : 'Quotes Included' }} ·
                    {{ $scan->exclude_citations ? 'Citations Excluded' : 'Citations Included' }} ·
                    Min Match: {{ $scan->min_words_threshold ?? 8 }} words
                    @if(!empty($scan->excluded_domains))
                        · {{ count($scan->excluded_domains) }} Domain(s) Ignored
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <!-- Diagnostic Score Cards -->
    <table style="width: 100%; margin: 12px 0;">
        <tr>
            <td style="width: 49%; border: 1px solid #e5e7eb; border-radius: 6px; padding: 12px; background-color: #f9fafb; vertical-align: top;">
                <div style="font-size: 8.5px; font-weight: bold; text-transform: uppercase; color: #6b7280;">Similarity Index</div>
                <div class="score-num">{{ number_format($breakdownData['similarity_percentage'], 1) }}%</div>
                <div class="score-desc">{{ $scan->similarity_level }} ({{ $matches->count() }} Matched Passages · {{ count($groupedSources) }} Sources)</div>
                <div class="mini-breakdown">
                    <span class="swatch" style="background:#e11d48;"></span>Identical: <strong>{{ number_format($breakdownData['identical_percentage'], 1) }}%</strong> &nbsp;
                    <span class="swatch" style="background:#ea580c;"></span>Minor: <strong>{{ number_format($breakdownData['minor_changes_percentage'], 1) }}%</strong> &nbsp;
                    <span class="swatch" style="background:#ca8a04;"></span>Paraphrased: <strong>{{ number_format($breakdownData['paraphrased_percentage'], 1) }}%</strong>
                </div>
            </td>
            <td style="width: 2%;"></td>
            <td style="width: 49%; border: 1px solid #e5e7eb; border-radius: 6px; padding: 12px; background-color: #f9fafb; vertical-align: top;">
                <div style="font-size: 8.5px; font-weight: bold; text-transform: uppercase; color: #6b7280;">AI Content Detection</div>
                <div class="score-num">{{ number_format($scan->ai_percentage, 1) }}%</div>
                <div class="score-desc">{{ $scan->ai_level }} ({{ count($flaggedAiSegments) }} / {{ count($aiSegments) }} Sections Flagged)</div>
                <div class="mini-breakdown">
                    <span class="swatch" style="background:#2271b1;"></span>AI-Generated: <strong>{{ $aiHighPct }}%</strong> &nbsp;
                    <span class="swatch" style="background:#7dd3fc;"></span>Mixed: <strong>{{ $aiMixedPct }}%</strong> &nbsp;
                    <span class="swatch" style="background:#d1d5db;"></span>Human: <strong>{{ $aiHumanPct }}%</strong>
                </div>
            </td>
        </tr>
    </table>

    <!-- Grouped Identified Sources -->
    <div class="section-title">1. Identified Similarity Sources ({{ count($groupedSources) }})</div>
    @if(count($groupedSources) > 0)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 5%;">#</th>
                    <th style="width: 48%;">Source Title &amp; URL</th>
                    <th style="width: 27%;">Match Breakdown</th>
                    <th style="width: 10%; text-align: right;">Passages</th>
                    <th style="width: 10%; text-align: right;">Doc Share</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($groupedSources, 0, 15) as $idx => $src)
                    <tr>
                        <td>{{ $idx + 1 }}</td>
                        <td>
                            <strong>{{ $src['title'] }}</strong><br>
                            <span class="url-text">{{ $src['url'] ?: $src['domain'] }}</span>
                        </td>
                        <td>
                            @if($src['identical'] > 0) Identical: <strong>{{ $src['identical'] }}</strong> &nbsp; @endif
                            @if($src['minor_changes'] > 0) Minor: <strong>{{ $src['minor_changes'] }}</strong> &nbsp; @endif
                            @if($src['paraphrased'] > 0) Paraphrased: <strong>{{ $src['paraphrased'] }}</strong> @endif
                        </td>
                        <td style="text-align: right;">{{ $src['count'] }}</td>
                        <td style="text-align: right;"><strong>{{ number_format($src['share'], 1) }}%</strong></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p style="font-size: 9.5px; color: #6b7280; font-style: italic;">No external matching sources detected under the active academic filters.</p>
    @endif

    <!-- Section-by-Section AI Breakdown -->
    <div class="section-title">2. Section-by-Section AI Detection Breakdown</div>
    @if(count($flaggedAiSegments) > 0)
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 9%;">Section</th>
                    <th style="width: 15%;">Classification</th>
                    <th style="width: 10%; text-align: right;">Confidence</th>
                    <th style="width: 66%;">Excerpt &amp; Diagnostic Reason</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($flaggedAiSegments, 0, 20) as $seg)
                    @php
                        $cls = $seg['classification'] ?? 'mixed';
                        $pillClass = $cls === 'ai_generated' ? 'pill-ai' : 'pill-mixed';
                        $pillLabel = $cls === 'ai_generated' ? 'AI-Generated' : 'Mixed';
                    @endphp
                    <tr>
                        <td><strong>#{{ $seg['index'] }}</strong><br><span style="font-size:8px;color:#6b7280;">{{ $seg['word_count'] ?? 0 }}w</span></td>
                        <td><span class="pill {{ $pillClass }}">{{ $pillLabel }}</span></td>
                        <td style="text-align: right;"><strong>{{ number_format((float) ($seg['ai_probability'] ?? 0), 0) }}%</strong></td>
                        <td>
                            <div style="font-style: italic; color: #4b5563; margin-bottom: 3px;">"{{ $seg['text_preview'] ?? '' }}"</div>
                            <div style="color: #111827;">{{ $seg['reason'] ?? '' }}</div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p style="font-size: 9.5px; color: #6b7280; font-style: italic;">No document sections exceeded the automated-writing threshold (Burstiness: {{ number_format((float) ($aiData['burstiness'] ?? 0), 0) }}, Lexical Diversity: {{ number_format((float) ($aiData['perplexity'] ?? 0), 0) }}).</p>
    @endif

    <!-- Highlighted Full Manuscript Appendix -->
    <div class="section-title">3. Annotated Manuscript Inspection</div>
    <div class="legend-bar">
        Legend:
        <span class="hl-identical" style="padding:1px 4px;">Identical</span> &nbsp;
        <span class="hl-minor_changes" style="padding:1px 4px;">Minor Changes</span> &nbsp;
        <span class="hl-paraphrased" style="padding:1px 4px;">Paraphrased</span> &nbsp;
        <span class="hl-ai" style="padding:1px 4px;">AI-Flagged Section</span>
    </div>
    <div class="manuscript-body">{!! $renderedHtml !!}</div>

    <div class="footer">
        KDAnalytiks Academic Originality Certificate · Report KD-PLG-{{ str_pad($scan->id, 6, '0', STR_PAD_LEFT) }} · Generated {{ now()->format('Y-m-d H:i') }} UTC
    </div>
</body>

</html>
