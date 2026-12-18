@extends('layouts.app')

@section('title', __('Originality Diagnostic Report — ') . $scan->title)
@section('meta_robots', 'noindex, nofollow')

@section('content')
    @php
        $fullContent = $scan->content ?? '';
        $contentLen = mb_strlen($fullContent);

        $allMatches = $scan->matches->sortBy('start_offset')->values();
        $filteredOutIds = $breakdown['filtered_out_match_ids'] ?? [];
        $filteredOutMap = array_flip($filteredOutIds);

        $aiSegments = $aiAnalysis['aiSegments'] ?? [];
        $flaggedAiSegments = array_values(array_filter($aiSegments, fn($s) => ($s['classification'] ?? 'human') !== 'human'));

        // Build non-overlapping interval sweep combining AI blocks and Plagiarism matches cleanly
        $boundaries = [0, $contentLen];
        foreach ($allMatches as $m) {
            $s = max(0, min($contentLen, (int) $m->start_offset));
            $e = max($s, min($contentLen, (int) $m->end_offset));
            if ($e > $s) {
                $boundaries[] = $s;
                $boundaries[] = $e;
            }
        }
        foreach ($aiSegments as $seg) {
            if (($seg['classification'] ?? 'human') === 'human') {
                continue;
            }
            $s = max(0, min($contentLen, (int) ($seg['start_offset'] ?? 0)));
            $e = max($s, min($contentLen, (int) ($seg['end_offset'] ?? 0)));
            if ($e > $s) {
                $boundaries[] = $s;
                $boundaries[] = $e;
            }
        }

        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries);

        $renderedManuscript = '';
        $emittedMatchAnchor = [];
        $emittedAiAnchor = [];

        for ($i = 0; $i < count($boundaries) - 1; $i++) {
            $segStart = $boundaries[$i];
            $segEnd = $boundaries[$i + 1];
            if ($segEnd <= $segStart) {
                continue;
            }

            $pieceText = e(mb_substr($fullContent, $segStart, $segEnd - $segStart));

            // Find highest-priority plagiarism match covering this slice
            $coveringMatch = null;
            foreach ($allMatches as $m) {
                if ($m->start_offset <= $segStart && $m->end_offset >= $segEnd) {
                    if ($coveringMatch === null || $m->similarity_score > $coveringMatch->similarity_score) {
                        $coveringMatch = $m;
                    }
                }
            }

            // Find AI segment covering this slice
            $coveringAi = null;
            foreach ($aiSegments as $aiSeg) {
                if (($aiSeg['classification'] ?? 'human') === 'human') {
                    continue;
                }
                if (($aiSeg['start_offset'] ?? 0) <= $segStart && ($aiSeg['end_offset'] ?? 0) >= $segEnd) {
                    $coveringAi = $aiSeg;
                    break;
                }
            }

            $inner = $pieceText;

            if ($coveringMatch !== null) {
                $mId = $coveringMatch->id;
                $cat = $coveringMatch->match_category ?: 'identical';
                $isMuted = isset($filteredOutMap[$mId]) ? ' match-muted' : '';
                $anchorAttr = !isset($emittedMatchAnchor[$mId]) ? ' id="match-span-' . $mId . '"' : '';
                $emittedMatchAnchor[$mId] = true;
                $titleAttr = e(($coveringMatch->source_domain ?? 'Source') . ' · ' . $coveringMatch->category_label . ' (' . number_format($coveringMatch->similarity_score, 0) . '%)');
                $inner = '<mark' . $anchorAttr . ' data-match-id="' . $mId . '" data-category="' . e($cat) . '" class="plg-mark plg-cat-' . e($cat) . $isMuted . '" @click.stop="selectMatch(' . $mId . ')" title="' . $titleAttr . '">' . $inner . '</mark>';
            }

            if ($coveringAi !== null) {
                $aiIdx = (int) $coveringAi['index'];
                $aiCls = $coveringAi['classification'] === 'ai_generated' ? 'ai-high' : 'ai-mixed';
                $anchorAttr = !isset($emittedAiAnchor[$aiIdx]) ? ' id="ai-span-' . $aiIdx . '"' : '';
                $emittedAiAnchor[$aiIdx] = true;
                $aiTitle = e('Section ' . $aiIdx . ' · ' . number_format((float) $coveringAi['ai_probability'], 0) . '% AI probability — ' . ($coveringAi['reason'] ?? ''));
                $inner = '<span' . $anchorAttr . ' data-ai-index="' . $aiIdx . '" class="ai-mark ' . $aiCls . '" @click="selectAiSection(' . $aiIdx . ')" title="' . $aiTitle . '">' . $inner . '</span>';
            }

            $renderedManuscript .= $inner;
        }

        // Group matches by Source URL/Domain for Copyleaks-style source navigation
        $totalDocWords = max(1, (int) $scan->word_count);
        $groupedSources = [];
        foreach ($allMatches as $m) {
            $key = $m->source_url ?: ($m->source_domain ?: 'source-' . $m->id);
            if (!isset($groupedSources[$key])) {
                $groupedSources[$key] = [
                    'key' => md5($key),
                    'url' => $m->source_url,
                    'domain' => $m->source_domain ?: 'Web Source',
                    'title' => $m->source_title ?: ($m->source_domain ?: 'Identified Source'),
                    'type' => $m->match_type ?: 'web',
                    'matches' => [],
                    'matched_words' => 0,
                    'highest_similarity' => 0.0,
                    'categories' => ['identical' => 0, 'minor_changes' => 0, 'paraphrased' => 0],
                ];
            }
            $groupedSources[$key]['matches'][] = $m;
            $groupedSources[$key]['matched_words'] += $m->effective_word_count;
            $groupedSources[$key]['highest_similarity'] = max($groupedSources[$key]['highest_similarity'], (float) $m->similarity_score);
            $cat = $m->match_category ?: 'identical';
            if (isset($groupedSources[$key]['categories'][$cat])) {
                $groupedSources[$key]['categories'][$cat]++;
            }
        }
        foreach ($groupedSources as &$gs) {
            $gs['document_share'] = round(min(100.0, ($gs['matched_words'] / $totalDocWords) * 100.0), 1);
        }
        unset($gs);
        usort($groupedSources, fn($a, $b) => $b['matched_words'] <=> $a['matched_words']);

        // Helper for word-level diff highlighting between original snippet and matched source text
        $highlightSharedWords = function (string $original, string $source): string {
            $sourceTokens = preg_split('/\s+/u', mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $source)), -1, PREG_SPLIT_NO_EMPTY);
            $sourceSet = array_flip(array_filter($sourceTokens, fn($w) => mb_strlen($w) >= 3));
            $origTokens = preg_split('/(\s+)/u', $original, -1, PREG_SPLIT_DELIM_CAPTURE);
            $out = '';
            foreach ($origTokens as $tok) {
                $norm = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]/u', '', $tok));
                if ($norm !== '' && isset($sourceSet[$norm])) {
                    $out .= '<span class="bg-rose-100 text-rose-900 font-semibold px-0.5 rounded-sm">' . e($tok) . '</span>';
                } else {
                    $out .= e($tok);
                }
            }
            return $out;
        };

        $aiEvaluatedWords = max(1, (int) ($aiAnalysis['totalEvaluatedWords'] ?? $scan->word_count));
        $aiHighPct = round((($aiAnalysis['aiWordCount'] ?? 0) / $aiEvaluatedWords) * 100, 1);
        $aiMixedPct = round((($aiAnalysis['mixedWordCount'] ?? 0) / $aiEvaluatedWords) * 100, 1);
        $aiHumanPct = round(max(0, 100 - $aiHighPct - $aiMixedPct), 1);
    @endphp

    <style>
        /* Editorial Similarity Highlights */
        .plg-mark {
            border-radius: 2px;
            padding: 1px 2px;
            cursor: pointer;
            transition: background-color 0.15s ease, box-shadow 0.15s ease;
            color: #111827;
        }
        .plg-cat-identical {
            background-color: #ffe4e6;
            border-bottom: 2px solid #e11d48;
        }
        .plg-cat-identical:hover { background-color: #fecdd3; }

        .plg-cat-minor_changes {
            background-color: #ffedd5;
            border-bottom: 2px solid #ea580c;
        }
        .plg-cat-minor_changes:hover { background-color: #fed7aa; }

        .plg-cat-paraphrased {
            background-color: #fef9c3;
            border-bottom: 2px solid #ca8a04;
        }
        .plg-cat-paraphrased:hover { background-color: #fef08a; }

        .plg-mark.match-muted {
            background-color: transparent !important;
            border-bottom-color: transparent !important;
            cursor: text !important;
            padding: 0 !important;
        }
        .plg-mark.match-active {
            box-shadow: 0 0 0 2px #111827;
        }

        /* Editorial Slate-Blue AI Highlights (no purple / neon cliches) */
        .ai-mark {
            cursor: pointer;
            transition: background-color 0.15s ease;
        }
        .ai-mark.ai-high {
            background-color: rgba(34, 113, 177, 0.13);
            border-bottom: 2px dashed #2271b1;
        }
        .ai-mark.ai-mixed {
            background-color: rgba(14, 165, 233, 0.08);
            border-bottom: 1px dotted #0284c7;
        }
        .ai-mark.ai-active {
            background-color: rgba(34, 113, 177, 0.24) !important;
        }

        /* Overlay Mode Visibility Controls */
        .mode-similarity .ai-mark {
            background-color: transparent !important;
            border-bottom: none !important;
            cursor: text;
        }
        .mode-ai .plg-mark {
            background-color: transparent !important;
            border-bottom: none !important;
            padding: 0 !important;
            cursor: text;
        }
    </style>

    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 space-y-5" x-data="plagiarismReportViewer()">

        <!-- Top Navigation & Title Bar -->
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 border-b border-gray-200 pb-4">
            <div class="space-y-1">
                <div class="flex items-center gap-2">
                    <a href="{{ route('plagiarism.index') }}"
                        class="text-xs font-semibold text-[#2271b1] hover:underline inline-flex items-center gap-1">
                        <i class="fa-solid fa-arrow-left text-[10px]"></i>
                        <span>{{ __('Scan History') }}</span>
                    </a>
                    <span class="text-gray-300">/</span>
                    <span class="text-xs text-gray-500 font-medium">{{ __('Originality Report') }}</span>
                </div>
                <h1 class="text-xl font-bold text-gray-900 tracking-tight">{{ $scan->title }}</h1>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500">
                    <span>{{ number_format($scan->word_count) }} {{ __('Words') }}</span>
                    <span>&bull;</span>
                    <span>{{ $scan->created_at->format('M d, Y · H:i') }}</span>
                    @if($scan->original_filename)
                        <span>&bull;</span>
                        <span class="text-gray-400 truncate max-w-xs">{{ $scan->original_filename }}</span>
                    @endif
                </div>
            </div>

            <div class="flex items-center gap-2.5">
                <a href="{{ route('plagiarism.pdf', $scan) }}"
                    class="inline-flex items-center gap-2 px-4 py-2.5 bg-gray-900 hover:bg-black text-white text-xs font-semibold rounded-xl shadow-sm transition-all">
                    <i class="fa-solid fa-file-pdf"></i>
                    <span>{{ __('Download PDF Report') }}</span>
                </a>
            </div>
        </div>

        <!-- Executive Composition Summary Strip (Copyleaks-Style Breakdown) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <!-- Plagiarism Breakdown Card -->
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <div>
                        <span class="text-[10px] uppercase font-bold tracking-wider text-gray-400 block">{{ __('Similarity Index') }}</span>
                        <div class="flex items-baseline gap-2 mt-0.5">
                            <span class="text-2xl font-bold text-gray-900" x-text="similarityPercentage + '%'">{{ number_format($breakdown['similarity_percentage'], 1) }}%</span>
                            <span class="text-[11px] font-semibold px-2 py-0.5 rounded-md"
                                :class="similarityPercentage > 25 ? 'bg-rose-50 text-rose-700 border border-rose-200' : (similarityPercentage > 10 ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-emerald-50 text-emerald-700 border border-emerald-200')"
                                x-text="similarityLevel">{{ $scan->similarity_level }}</span>
                        </div>
                    </div>
                    <div class="text-right text-[11px] text-gray-500">
                        <div><strong class="text-gray-800" x-text="activeMatchesCount">{{ count($breakdown['active_match_ids']) }}</strong> {{ __('active passages') }}</div>
                        <div><strong class="text-gray-800">{{ count($groupedSources) }}</strong> {{ __('unique sources') }}</div>
                    </div>
                </div>

                <!-- Stacked Composition Bar -->
                <div class="w-full h-2.5 bg-gray-100 rounded-full overflow-hidden flex">
                    <div class="bg-rose-500 h-full transition-all" :style="'width: ' + matchBreakdown.identical_percentage + '%'" title="Identical"></div>
                    <div class="bg-orange-500 h-full transition-all" :style="'width: ' + matchBreakdown.minor_changes_percentage + '%'" title="Minor Changes"></div>
                    <div class="bg-yellow-400 h-full transition-all" :style="'width: ' + matchBreakdown.paraphrased_percentage + '%'" title="Paraphrased"></div>
                </div>

                <div class="grid grid-cols-4 gap-2 text-[11px]">
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-rose-500 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Identical') }}: <strong class="text-gray-900" x-text="matchBreakdown.identical_percentage + '%'"></strong></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-orange-500 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Minor') }}: <strong class="text-gray-900" x-text="matchBreakdown.minor_changes_percentage + '%'"></strong></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-yellow-400 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Paraphrased') }}: <strong class="text-gray-900" x-text="matchBreakdown.paraphrased_percentage + '%'"></strong></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-gray-200 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Original') }}: <strong class="text-gray-900" x-text="matchBreakdown.original_percentage + '%'"></strong></span>
                    </div>
                </div>
            </div>

            <!-- AI Detection Breakdown Card -->
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <div>
                        <span class="text-[10px] uppercase font-bold tracking-wider text-gray-400 block">{{ __('AI Content Detection') }}</span>
                        <div class="flex items-baseline gap-2 mt-0.5">
                            <span class="text-2xl font-bold text-gray-900">{{ number_format($scan->ai_percentage, 1) }}%</span>
                            <span class="text-[11px] font-semibold px-2 py-0.5 rounded-md {{ $scan->ai_percentage >= 70 ? 'bg-sky-50 text-[#2271b1] border border-sky-200' : ($scan->ai_percentage >= 35 ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-emerald-50 text-emerald-700 border border-emerald-200') }}">
                                {{ $scan->ai_level }}
                            </span>
                        </div>
                    </div>
                    <div class="text-right text-[11px] text-gray-500">
                        <div><strong class="text-gray-800">{{ count($flaggedAiSegments) }}</strong> / {{ count($aiSegments) }} {{ __('sections flagged') }}</div>
                        <div>{{ __('Burstiness') }}: <strong class="text-gray-800">{{ number_format((float) ($aiAnalysis['burstiness'] ?? 0), 0) }}</strong> · {{ __('Diversity') }}: <strong class="text-gray-800">{{ number_format((float) ($aiAnalysis['perplexity'] ?? 0), 0) }}</strong></div>
                    </div>
                </div>

                <!-- Stacked AI Composition Bar -->
                <div class="w-full h-2.5 bg-gray-100 rounded-full overflow-hidden flex">
                    <div class="bg-[#2271b1] h-full" style="width: {{ $aiHighPct }}%" title="AI-Generated"></div>
                    <div class="bg-sky-300 h-full" style="width: {{ $aiMixedPct }}%" title="Mixed"></div>
                </div>

                <div class="grid grid-cols-3 gap-2 text-[11px]">
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-[#2271b1] flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('AI-Generated') }}: <strong class="text-gray-900">{{ $aiHighPct }}%</strong></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-sky-300 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Mixed') }}: <strong class="text-gray-900">{{ $aiMixedPct }}%</strong></span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-gray-200 flex-shrink-0"></span>
                        <span class="text-gray-600">{{ __('Human') }}: <strong class="text-gray-900">{{ $aiHumanPct }}%</strong></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Dual-Pane Layout -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">

            <!-- Left Pane: Manuscript Reader (Col 7) -->
            <div class="lg:col-span-7 bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden flex flex-col">
                <div class="px-5 py-3 border-b border-gray-200 bg-gray-50/70 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-book-open text-xs text-gray-400"></i>
                        <h2 class="text-xs font-bold text-gray-800">{{ __('Document Inspector') }}</h2>
                    </div>

                    <!-- Overlay Mode Switcher -->
                    <div class="inline-flex rounded-lg border border-gray-200 bg-white p-0.5 text-[11px] font-semibold">
                        <button type="button" @click="overlayMode = 'combined'"
                            :class="overlayMode === 'combined' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:text-gray-900'"
                            class="px-2.5 py-1 rounded-md transition-colors">
                            {{ __('Combined') }}
                        </button>
                        <button type="button" @click="overlayMode = 'similarity'"
                            :class="overlayMode === 'similarity' ? 'bg-gray-900 text-white' : 'text-gray-600 hover:text-gray-900'"
                            class="px-2.5 py-1 rounded-md transition-colors">
                            {{ __('Similarity') }}
                        </button>
                        <button type="button" @click="overlayMode = 'ai'"
                            :class="overlayMode === 'ai' ? 'bg-[#2271b1] text-white' : 'text-gray-600 hover:text-gray-900'"
                            class="px-2.5 py-1 rounded-md transition-colors">
                            {{ __('AI Detection') }}
                        </button>
                    </div>
                </div>

                <!-- Highlight Legend -->
                <div class="px-5 py-2 border-b border-gray-100 bg-white flex flex-wrap items-center gap-x-4 gap-y-1 text-[10.5px] text-gray-500">
                    <span class="inline-flex items-center gap-1.5" x-show="overlayMode !== 'ai'">
                        <span class="w-3 h-2 rounded-sm bg-rose-100 border-b-2 border-rose-500 inline-block"></span>
                        {{ __('Identical') }}
                    </span>
                    <span class="inline-flex items-center gap-1.5" x-show="overlayMode !== 'ai'">
                        <span class="w-3 h-2 rounded-sm bg-orange-100 border-b-2 border-orange-500 inline-block"></span>
                        {{ __('Minor Changes') }}
                    </span>
                    <span class="inline-flex items-center gap-1.5" x-show="overlayMode !== 'ai'">
                        <span class="w-3 h-2 rounded-sm bg-yellow-100 border-b-2 border-yellow-600 inline-block"></span>
                        {{ __('Paraphrased') }}
                    </span>
                    <span class="inline-flex items-center gap-1.5" x-show="overlayMode !== 'similarity'">
                        <span class="w-3 h-2 rounded-sm bg-sky-100 border-b-2 border-dashed border-[#2271b1] inline-block"></span>
                        {{ __('AI-Flagged Section') }}
                    </span>
                </div>

                <div class="p-6 md:p-8 max-h-[780px] overflow-y-auto font-serif text-sm leading-loose text-gray-800 select-text"
                    id="manuscript-viewport"
                    :class="'mode-' + overlayMode">
                    <div class="text-justify whitespace-pre-wrap">{!! $renderedManuscript !!}</div>
                </div>
            </div>

            <!-- Right Pane: Tabbed Diagnostic Inspector (Col 5) -->
            <div class="lg:col-span-5 bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden flex flex-col">

                <!-- Inspector Tabs -->
                <div class="grid grid-cols-3 border-b border-gray-200 bg-gray-50/70 text-xs font-semibold">
                    <button type="button" @click="rightTab = 'sources'"
                        :class="rightTab === 'sources' ? 'bg-white text-gray-900 border-b-2 border-gray-900' : 'text-gray-500 hover:text-gray-800'"
                        class="py-3 px-2 text-center transition-colors">
                        {{ __('Sources') }}
                        <span class="ml-1 text-[10px] px-1.5 py-0.5 rounded-full bg-gray-200/80 text-gray-700">{{ count($groupedSources) }}</span>
                    </button>
                    <button type="button" @click="rightTab = 'ai'"
                        :class="rightTab === 'ai' ? 'bg-white text-[#2271b1] border-b-2 border-[#2271b1]' : 'text-gray-500 hover:text-gray-800'"
                        class="py-3 px-2 text-center transition-colors">
                        {{ __('AI Sections') }}
                        <span class="ml-1 text-[10px] px-1.5 py-0.5 rounded-full bg-sky-100 text-[#2271b1]">{{ count($flaggedAiSegments) }}</span>
                    </button>
                    <button type="button" @click="rightTab = 'filters'"
                        :class="rightTab === 'filters' ? 'bg-white text-gray-900 border-b-2 border-gray-900' : 'text-gray-500 hover:text-gray-800'"
                        class="py-3 px-2 text-center transition-colors">
                        {{ __('Filters') }}
                    </button>
                </div>

                <!-- TAB 1: Grouped Sources & Word-Level Diff -->
                <div x-show="rightTab === 'sources'" class="p-3 space-y-3 max-h-[760px] overflow-y-auto">
                    @forelse($groupedSources as $sIdx => $source)
                        <div class="rounded-lg border border-gray-200 bg-white overflow-hidden">
                            <!-- Source Group Header -->
                            <div class="p-3 bg-gray-50/60 border-b border-gray-100 flex items-start justify-between gap-2">
                                <div class="min-w-0 space-y-0.5">
                                    <div class="flex items-center gap-1.5">
                                        <span class="w-5 h-5 rounded-full bg-gray-900 text-white text-[10px] font-bold flex items-center justify-center flex-shrink-0">
                                            {{ $sIdx + 1 }}
                                        </span>
                                        <span class="text-xs font-bold text-gray-900 truncate">{{ $source['domain'] }}</span>
                                        @if($source['type'] === 'academic')
                                            <span class="text-[9px] uppercase font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">{{ __('Academic') }}</span>
                                        @endif
                                    </div>
                                    <p class="text-[11px] text-gray-500 truncate pl-6.5">{{ $source['title'] }}</p>
                                    @if($source['url'])
                                        <a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer"
                                            class="inline-flex items-center gap-1 pl-6.5 text-[10.5px] font-medium text-[#2271b1] hover:underline truncate max-w-full">
                                            <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i>
                                            <span class="truncate">{{ $source['url'] }}</span>
                                        </a>
                                    @endif
                                </div>

                                <div class="text-right flex-shrink-0">
                                    <div class="text-sm font-bold text-gray-900">{{ number_format($source['document_share'], 1) }}%</div>
                                    <div class="text-[10px] text-gray-500">{{ count($source['matches']) }} {{ count($source['matches']) === 1 ? __('passage') : __('passages') }}</div>
                                </div>
                            </div>

                            <!-- Individual Matched Passages under this Source -->
                            <div class="divide-y divide-gray-100">
                                @foreach($source['matches'] as $match)
                                    @php
                                        $cat = $match->match_category ?: 'identical';
                                        $catBadgeClass = match ($cat) {
                                            'minor_changes' => 'bg-orange-50 text-orange-800 border-orange-200',
                                            'paraphrased' => 'bg-yellow-50 text-yellow-800 border-yellow-200',
                                            default => 'bg-rose-50 text-rose-800 border-rose-200',
                                        };
                                    @endphp
                                    <div id="source-card-{{ $match->id }}"
                                        :class="[
                                            selectedMatchId === {{ $match->id }} ? 'bg-sky-50/40 ring-1 ring-inset ring-[#2271b1]' : '',
                                            filteredOutMatchIds.includes({{ $match->id }}) ? 'opacity-50' : ''
                                        ]"
                                        class="p-3 space-y-2 transition-colors">

                                        <div class="flex items-center justify-between gap-2">
                                            <div class="flex items-center gap-1.5">
                                                <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded border {{ $catBadgeClass }}">
                                                    {{ $match->category_label }}
                                                </span>
                                                <span class="text-[10.5px] font-semibold text-gray-600">
                                                    {{ number_format($match->similarity_score, 0) }}% {{ __('match') }} · {{ $match->effective_word_count }} {{ __('words') }}
                                                </span>
                                            </div>

                                            <div class="flex items-center gap-2">
                                                <button type="button" @click="jumpToMatch({{ $match->id }})"
                                                    class="text-[10.5px] font-semibold text-[#2271b1] hover:underline">
                                                    {{ __('Locate') }}
                                                </button>
                                                <button type="button" @click="toggleMatchExclusion({{ $match->id }})"
                                                    class="text-[10.5px] font-semibold text-gray-500 hover:text-gray-800">
                                                    <span x-text="excludedMatchIds.includes({{ $match->id }}) ? '{{ __('Restore') }}' : '{{ __('Exclude') }}'">
                                                        {{ $match->is_excluded ? __('Restore') : __('Exclude') }}
                                                    </span>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Word-Level Diff Comparison -->
                                        <div class="bg-gray-50 p-2.5 rounded-md border border-gray-100 text-[11.5px] space-y-2">
                                            <div>
                                                <span class="text-[9.5px] uppercase font-bold text-gray-400 block tracking-wider">{{ __('Your Document (matching terms highlighted)') }}</span>
                                                <p class="text-gray-800 mt-0.5 leading-relaxed">{!! $highlightSharedWords((string) $match->original_snippet, (string) $match->matched_text) !!}</p>
                                            </div>
                                            <div class="pt-1.5 border-t border-gray-200/70">
                                                <span class="text-[9.5px] uppercase font-bold text-gray-400 block tracking-wider">{{ __('Matched Source Excerpt') }}</span>
                                                <p class="text-gray-600 mt-0.5 leading-relaxed">{{ $match->matched_text }}</p>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @empty
                        <div class="p-8 text-center space-y-2">
                            <i class="fa-solid fa-circle-check text-2xl text-emerald-500"></i>
                            <h4 class="text-xs font-bold text-gray-800">{{ __('No Overlapping Sources Detected') }}</h4>
                            <p class="text-[11px] text-gray-500 leading-relaxed">
                                {{ __('No significant verbatim, lightly edited, or paraphrased overlaps were found across indexed web and scholarly sources.') }}
                            </p>
                        </div>
                    @endforelse
                </div>

                <!-- TAB 2: Section-by-Section AI Detection Inspector -->
                <div x-show="rightTab === 'ai'" x-cloak class="p-3 space-y-3 max-h-[760px] overflow-y-auto">
                    <!-- Recommendations & Linguistic Signals -->
                    @if(!empty($aiAnalysis['recommendations']))
                        <div class="p-3 rounded-lg bg-gray-50 border border-gray-200 space-y-1.5">
                            <span class="text-[10px] uppercase font-bold tracking-wider text-gray-500 block">{{ __('Diagnostic Summary') }}</span>
                            <ul class="space-y-1 text-[11.5px] text-gray-700 list-disc pl-4">
                                @foreach($aiAnalysis['recommendations'] as $rec)
                                    <li>{{ $rec }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if(!empty($aiAnalysis['flaggedWords']))
                        <div class="p-3 rounded-lg bg-white border border-gray-200 space-y-2">
                            <span class="text-[10px] uppercase font-bold tracking-wider text-gray-500 block">{{ __('Recurring Formulaic Phrases') }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach(array_slice($aiAnalysis['flaggedWords'], 0, 12) as $fw)
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-sky-50 text-[#2271b1] border border-sky-200 text-[11px] font-medium">
                                        {{ $fw['word'] }}
                                        <span class="text-[10px] text-gray-500">×{{ $fw['count'] }}</span>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <!-- Filter Toggle for AI Sections -->
                    <div class="flex items-center justify-between pt-1">
                        <span class="text-[11px] font-bold text-gray-700">{{ __('Section-by-Section Map') }}</span>
                        <label class="inline-flex items-center gap-1.5 text-[11px] text-gray-600 cursor-pointer">
                            <input type="checkbox" x-model="showOnlyFlaggedAi" class="rounded border-gray-300 text-[#2271b1]">
                            <span>{{ __('Flagged only') }}</span>
                        </label>
                    </div>

                    @forelse($aiSegments as $seg)
                        @php
                            $cls = $seg['classification'] ?? 'human';
                            $prob = (float) ($seg['ai_probability'] ?? 0);
                            $badgeStyle = match ($cls) {
                                'ai_generated' => 'bg-[#2271b1] text-white',
                                'mixed' => 'bg-sky-100 text-[#2271b1] border border-sky-200',
                                default => 'bg-emerald-50 text-emerald-700 border border-emerald-200',
                            };
                            $labelText = match ($cls) {
                                'ai_generated' => __('AI-Generated'),
                                'mixed' => __('Mixed'),
                                default => __('Human'),
                            };
                        @endphp
                        <div id="ai-card-{{ $seg['index'] }}"
                            x-show="!showOnlyFlaggedAi || '{{ $cls }}' !== 'human'"
                            @click="jumpToAiSection({{ $seg['index'] }})"
                            :class="selectedAiIndex === {{ $seg['index'] }} ? 'ring-2 ring-[#2271b1] bg-sky-50/40' : 'hover:bg-gray-50'"
                            class="p-3 rounded-lg border border-gray-200 cursor-pointer transition-all space-y-2 bg-white">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="text-[11px] font-bold text-gray-800">{{ __('Section') }} {{ $seg['index'] }}</span>
                                    <span class="text-[10.5px] text-gray-400">{{ $seg['word_count'] ?? 0 }} {{ __('words') }}</span>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <span class="text-[10px] font-semibold px-2 py-0.5 rounded {{ $badgeStyle }}">
                                        {{ $labelText }} · {{ number_format($prob, 0) }}%
                                    </span>
                                </div>
                            </div>

                            <p class="text-[11.5px] text-gray-600 italic line-clamp-2 leading-relaxed">"{{ $seg['text_preview'] ?? '' }}"</p>

                            @if(!empty($seg['reason']))
                                <p class="text-[11px] text-gray-700 bg-gray-50 px-2.5 py-1.5 rounded border border-gray-100">
                                    {{ $seg['reason'] }}
                                </p>
                            @endif

                            @if(!empty($seg['flagged_phrases']))
                                <div class="flex flex-wrap gap-1">
                                    @foreach($seg['flagged_phrases'] as $fp)
                                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-gray-100 text-gray-600">{{ $fp }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="p-6 text-center text-xs text-gray-500">
                            {{ __('No section-level AI breakdown is available for this older scan. Re-run the document to generate a full section map.') }}
                        </div>
                    @endforelse
                </div>

                <!-- TAB 3: Academic Exclusion Filters -->
                <div x-show="rightTab === 'filters'" x-cloak class="p-4 space-y-4">
                    <p class="text-[11.5px] text-gray-500 leading-relaxed">
                        {{ __('Exclude standard academic elements or specific domains to dynamically recalculate the net similarity score and update manuscript highlights.') }}
                    </p>

                    <div class="space-y-2">
                        <label class="flex items-center justify-between p-2.5 rounded-lg border border-gray-200 hover:bg-gray-50 cursor-pointer text-xs">
                            <span class="font-medium text-gray-700">{{ __('Exclude References & Bibliography') }}</span>
                            <input type="checkbox" x-model="excludeReferences" class="rounded border-gray-300 text-[#2271b1]">
                        </label>
                        <label class="flex items-center justify-between p-2.5 rounded-lg border border-gray-200 hover:bg-gray-50 cursor-pointer text-xs">
                            <span class="font-medium text-gray-700">{{ __('Exclude Direct Quotations') }}</span>
                            <input type="checkbox" x-model="excludeQuotes" class="rounded border-gray-300 text-[#2271b1]">
                        </label>
                        <label class="flex items-center justify-between p-2.5 rounded-lg border border-gray-200 hover:bg-gray-50 cursor-pointer text-xs">
                            <span class="font-medium text-gray-700">{{ __('Exclude In-Text Citations') }}</span>
                            <input type="checkbox" x-model="excludeCitations" class="rounded border-gray-300 text-[#2271b1]">
                        </label>
                    </div>

                    <div class="pt-1">
                        <div class="flex items-center justify-between text-xs text-gray-600 mb-1.5">
                            <span>{{ __('Minimum Match Length') }}</span>
                            <strong class="text-gray-900" x-text="minWordsThreshold + ' words'"></strong>
                        </div>
                        <input type="range" min="4" max="20" step="1" x-model="minWordsThreshold"
                            class="w-full h-1.5 bg-gray-200 rounded-lg appearance-none cursor-pointer accent-[#2271b1]">
                    </div>

                    <div class="pt-2 border-t border-gray-100 space-y-2">
                        <label class="block text-xs font-bold text-gray-700">{{ __('Ignored Domains') }}</label>
                        <div class="flex gap-2">
                            <input type="text" x-model="newDomainInput" @keydown.enter.prevent="addDomain()" placeholder="example.org"
                                class="flex-1 px-2.5 py-1.5 text-xs bg-gray-50 border border-gray-200 rounded-lg focus:bg-white focus:ring-1 focus:ring-[#2271b1]">
                            <button type="button" @click="addDomain()"
                                class="px-3 py-1.5 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-semibold rounded-lg">
                                {{ __('Add') }}
                            </button>
                        </div>

                        <template x-if="excludedDomains.length > 0">
                            <div class="flex flex-wrap gap-1.5 pt-1">
                                <template x-for="domain in excludedDomains" :key="domain">
                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-gray-100 text-gray-700 text-[11px] border border-gray-200">
                                        <span x-text="domain"></span>
                                        <button type="button" @click="removeDomain(domain)" class="text-gray-400 hover:text-rose-600">&times;</button>
                                    </span>
                                </template>
                            </div>
                        </template>
                    </div>

                    <div class="pt-3 border-t border-gray-100 flex items-center justify-between">
                        <span class="text-[11px] text-emerald-700 font-medium" x-show="filterUpdatedMessage" x-text="filterUpdatedMessage" x-cloak></span>
                        <span class="text-[11px] text-gray-400" x-show="!filterUpdatedMessage">{{ __('Recalculates live') }}</span>
                        <button type="button" @click="applyAllFilters()" :disabled="isApplyingFilters"
                            class="inline-flex items-center gap-1.5 px-4 py-2 bg-[#2271b1] hover:bg-[#135e96] text-white text-xs font-semibold rounded-lg shadow-sm disabled:opacity-50">
                            <i class="fa-solid fa-spinner fa-spin text-xs" x-show="isApplyingFilters" x-cloak></i>
                            <span>{{ __('Apply Filters') }}</span>
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script>
        function plagiarismReportViewer() {
            return {
                overlayMode: 'combined',
                rightTab: 'sources',
                showOnlyFlaggedAi: false,
                selectedMatchId: null,
                selectedAiIndex: null,

                similarityPercentage: {{ $breakdown['similarity_percentage'] }},
                similarityLevel: @js($scan->similarity_level),
                activeMatchesCount: {{ count($breakdown['active_match_ids']) }},
                matchBreakdown: @json([
                    'identical_percentage' => $breakdown['identical_percentage'],
                    'minor_changes_percentage' => $breakdown['minor_changes_percentage'],
                    'paraphrased_percentage' => $breakdown['paraphrased_percentage'],
                    'original_percentage' => $breakdown['original_percentage'],
                ]),

                excludeQuotes: {{ $scan->exclude_quotes ? 'true' : 'false' }},
                excludeReferences: {{ $scan->exclude_references ? 'true' : 'false' }},
                excludeCitations: {{ $scan->exclude_citations ? 'true' : 'false' }},
                minWordsThreshold: {{ $scan->min_words_threshold ?? 8 }},
                excludedDomains: @json($scan->excluded_domains ?? []),
                newDomainInput: '',
                isApplyingFilters: false,
                filterUpdatedMessage: '',
                excludedMatchIds: @json($scan->matches->where('is_excluded', true)->pluck('id')->values()),
                filteredOutMatchIds: @json($filteredOutIds),

                selectMatch(matchId) {
                    if (this.overlayMode === 'ai') return;
                    this.selectedMatchId = matchId;
                    this.rightTab = 'sources';
                    this.highlightActiveMark(matchId);
                    this.$nextTick(() => {
                        const card = document.getElementById('source-card-' + matchId);
                        if (card) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    });
                },

                jumpToMatch(matchId) {
                    this.selectedMatchId = matchId;
                    if (this.overlayMode === 'ai') this.overlayMode = 'combined';
                    this.highlightActiveMark(matchId);
                    const span = document.getElementById('match-span-' + matchId);
                    if (span) span.scrollIntoView({ behavior: 'smooth', block: 'center' });
                },

                highlightActiveMark(matchId) {
                    document.querySelectorAll('.plg-mark.match-active').forEach(el => el.classList.remove('match-active'));
                    document.querySelectorAll('.plg-mark[data-match-id="' + matchId + '"]').forEach(el => el.classList.add('match-active'));
                },

                selectAiSection(index) {
                    if (this.overlayMode === 'similarity') return;
                    this.selectedAiIndex = index;
                    this.rightTab = 'ai';
                    this.highlightActiveAi(index);
                    this.$nextTick(() => {
                        const card = document.getElementById('ai-card-' + index);
                        if (card) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    });
                },

                jumpToAiSection(index) {
                    this.selectedAiIndex = index;
                    if (this.overlayMode === 'similarity') this.overlayMode = 'combined';
                    this.highlightActiveAi(index);
                    const span = document.getElementById('ai-span-' + index);
                    if (span) span.scrollIntoView({ behavior: 'smooth', block: 'center' });
                },

                highlightActiveAi(index) {
                    document.querySelectorAll('.ai-mark.ai-active').forEach(el => el.classList.remove('ai-active'));
                    document.querySelectorAll('.ai-mark[data-ai-index="' + index + '"]').forEach(el => el.classList.add('ai-active'));
                },

                syncMutedHighlights() {
                    const mutedSet = new Set(this.filteredOutMatchIds);
                    document.querySelectorAll('.plg-mark').forEach(el => {
                        const id = parseInt(el.getAttribute('data-match-id'), 10);
                        if (mutedSet.has(id)) {
                            el.classList.add('match-muted');
                        } else {
                            el.classList.remove('match-muted');
                        }
                    });
                },

                applyAllFilters() {
                    this.isApplyingFilters = true;
                    this.filterUpdatedMessage = '';
                    this.sendExclusionRequest({
                        _token: '{{ csrf_token() }}',
                        exclude_references: this.excludeReferences ? 1 : 0,
                        exclude_quotes: this.excludeQuotes ? 1 : 0,
                        exclude_citations: this.excludeCitations ? 1 : 0,
                        min_words_threshold: parseInt(this.minWordsThreshold, 10)
                    }, null, true);
                },

                addDomain() {
                    const domain = this.newDomainInput.trim();
                    if (!domain) return;
                    this.newDomainInput = '';
                    this.sendExclusionRequest({
                        _token: '{{ csrf_token() }}',
                        add_excluded_domain: domain
                    });
                },

                removeDomain(domain) {
                    this.sendExclusionRequest({
                        _token: '{{ csrf_token() }}',
                        remove_excluded_domain: domain
                    });
                },

                toggleMatchExclusion(matchId) {
                    this.sendExclusionRequest({
                        _token: '{{ csrf_token() }}',
                        match_id: matchId
                    }, matchId);
                },

                sendExclusionRequest(payload, matchId = null, showToast = false) {
                    fetch('{{ route('plagiarism.toggle-exclusion', $scan) }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify(payload)
                    })
                        .then(res => res.json())
                        .then(data => {
                            this.isApplyingFilters = false;
                            if (data.success) {
                                this.similarityPercentage = data.similarity_percentage;
                                this.similarityLevel = data.similarity_level;
                                this.activeMatchesCount = data.active_matches_count;
                                if (data.match_breakdown) {
                                    this.matchBreakdown = data.match_breakdown;
                                }
                                if (data.excluded_domains) {
                                    this.excludedDomains = data.excluded_domains;
                                }
                                if (Array.isArray(data.filtered_out_match_ids)) {
                                    this.filteredOutMatchIds = data.filtered_out_match_ids;
                                    this.syncMutedHighlights();
                                }
                                if (matchId) {
                                    if (this.excludedMatchIds.includes(matchId)) {
                                        this.excludedMatchIds = this.excludedMatchIds.filter(id => id !== matchId);
                                    } else {
                                        this.excludedMatchIds.push(matchId);
                                    }
                                }
                                if (showToast) {
                                    this.filterUpdatedMessage = 'Filters applied';
                                    setTimeout(() => { this.filterUpdatedMessage = ''; }, 2500);
                                }
                            }
                        })
                        .catch(() => {
                            this.isApplyingFilters = false;
                        });
                }
            }
        }
    </script>
@endsection
