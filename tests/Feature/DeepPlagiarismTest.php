<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\PlagiarismScan;
use App\Models\PlagiarismMatch;
use App\Services\Ai\UnifiedAiDetectorService;
use App\Services\AiHumanizerService;
use App\Services\Plagiarism\AcademicTextPreprocessor;
use App\Services\Plagiarism\DeepTextAlignmentService;
use App\Services\Plagiarism\SimilarityDetectionService;
use App\Services\Plagiarism\WebDocumentScraperService;
use Tests\TestCase;

class DeepPlagiarismTest extends TestCase
{
    public function test_ai_probability_calibration_distinguishes_ai_from_human(): void
    {
        $detector = new UnifiedAiDetectorService();

        // 1. Classical AI Generated Text (formulaic transitions, uniform sentence length, no contractions)
        $aiText = "In conclusion, it is crucial to delve into the multifaceted realm of environmental policy. " .
            "Furthermore, this study serves as a testament to the revolutionary potential of green infrastructure. " .
            "Moreover, optimizing municipal frameworks plays a pivotal role in showcasing sustainable governance. " .
            "In summary, the interconnected tapestry of socio-economic factors underscores the paramount necessity of holistic reform.";

        $aiResult = $detector->analyze($aiText);
        $this->assertGreaterThanOrEqual(70.0, $aiResult['aiProbability'], "AI text should score >= 70% AI probability");
        $this->assertEquals('Highly Likely AI', $aiResult['riskLevel']);

        // 2. Natural Human Written Text (irregular burstiness, personal contractions, varied rhythm)
        $humanText = "I wasn't sure about the results at first. We collected about 400 survey forms across Nairobi, but half the respondents didn't even know what recycling meant. It's frustrating! But we kept going anyway.";

        $humanResult = $detector->analyze($humanText);
        $this->assertLessThanOrEqual(35.0, $humanResult['aiProbability'], "Human text should score <= 35% AI probability");
        $this->assertEquals('Likely Human', $humanResult['riskLevel']);
    }

    public function test_ai_detector_harmonization_matches_humanizer_score(): void
    {
        $groqClient = $this->createMock(\App\Services\GroqStreamingClient::class);
        $detector = new UnifiedAiDetectorService($groqClient);
        $humanizer = new AiHumanizerService($groqClient, $detector);

        $sampleText = "The socio-economic determinants influencing solid waste management in urban informal settlements require rigorous empirical inquiry.";

        $detectorScore = $detector->analyze($sampleText);
        $humanizerScore = $humanizer->analyzeText($sampleText);

        $this->assertEquals(
            $detectorScore['aiProbability'],
            $humanizerScore['aiProbability'],
            "AI Humanizer and Plagiarism detector must produce identical AI probability scores"
        );
    }

    public function test_deep_text_alignment_detects_100_percent_duplication(): void
    {
        $alignment = new DeepTextAlignmentService();

        $publishedWebArticle = "Solid waste governance in urban Kenya requires decentralization of waste collection trucks, enforcement of statutory penalties by NEMA, and community-led recycling initiatives.";

        $segment = [
            'text' => "Solid waste governance in urban Kenya requires decentralization of waste collection trucks, enforcement of statutory penalties by NEMA, and community-led recycling initiatives."
        ];

        $res = $alignment->alignSegmentAgainstDocument($segment, $publishedWebArticle, 6);

        $this->assertNotNull($res);
        $this->assertEquals(100.0, $res['similarity_score']);
    }

    public function test_domain_whitelisting_subtracts_matches(): void
    {
        $preprocessor = new AcademicTextPreprocessor();
        $scraper = new WebDocumentScraperService();
        $alignment = new DeepTextAlignmentService();
        $similarityService = new SimilarityDetectionService($preprocessor, $scraper, $alignment);

        $text = "The quick brown fox jumps over the lazy dog in the middle of a sunny green field.";

        $scan = new PlagiarismScan([
            'content' => $text,
            'excluded_domains' => ['kenpro.org'] // Whitelisted domain
        ]);

        $matches = [
            [
                'start_offset' => 0,
                'end_offset' => mb_strlen($text),
                'source_domain' => 'kenpro.org',
                'is_excluded' => false
            ],
            [
                'start_offset' => 0,
                'end_offset' => 20,
                'source_domain' => 'wikipedia.org',
                'is_excluded' => false
            ]
        ];

        // Should ignore the kenpro.org match because it's in excluded_domains
        $score = $similarityService->calculateNetSimilarity($text, $matches, $scan);

        // Only wikipedia (20 chars / ~4 words out of 16 words) should count
        $this->assertLessThan(50.0, $score);
    }

    public function test_citation_exclusion_preprocessor(): void
    {
        $preprocessor = new AcademicTextPreprocessor();

        $text = "Quantitative methodology ensures high structural validity.\n\n" .
            "(Orodho & Kombo, 2002)\n\n" .
            "Empirical data collection was conducted across Nairobi County.";

        $res = $preprocessor->preprocess($text, true, true, 5, true);

        $citationSeg = collect($res['segments'])->firstWhere('is_citation', true);
        $this->assertNotNull($citationSeg);
        $this->assertTrue($citationSeg['is_excluded']);
        $this->assertEquals('In-Text Citation', $citationSeg['exclusion_reason']);
    }

    public function test_section_level_ai_detection_maps_offsets_across_multiple_paragraphs(): void
    {
        $detector = new UnifiedAiDetectorService();

        $para1 = "In conclusion, it is crucial to delve into the multifaceted realm of environmental policy. " .
            "Furthermore, this study serves as a testament to the revolutionary potential of green infrastructure. " .
            "Moreover, optimizing municipal frameworks plays a pivotal role in showcasing sustainable governance. " .
            "In summary, the interconnected tapestry of socio-economic factors underscores the paramount necessity of holistic reform.";

        $para2 = "I wasn't sure about the field notes at first. We walked through Kibera for three days straight, " .
            "and half the shopkeepers didn't want to talk to us. It's messy work! Still, we logged 112 interviews.";

        $doc = $para1 . "\n\n" . $para2 . "\n\nReferences\nOrodho, J. (2009). Research Methods.";
        $bibOffset = mb_strpos($doc, "References");

        $result = $detector->analyze($doc, $bibOffset);

        $this->assertCount(2, $result['aiSegments']);
        $this->assertEquals('ai_generated', $result['aiSegments'][0]['classification']);
        $this->assertEquals('human', $result['aiSegments'][1]['classification']);
        $this->assertEquals(0, $result['aiSegments'][0]['start_offset']);
        $this->assertGreaterThan($result['aiSegments'][0]['end_offset'], $result['aiSegments'][1]['start_offset']);
        $this->assertLessThanOrEqual($bibOffset, $result['aiSegments'][1]['end_offset']);
    }

    public function test_deep_alignment_detects_paraphrased_passage_deep_in_source_document(): void
    {
        $alignment = new DeepTextAlignmentService();

        $padding = str_repeat("Unrelated introductory background narrative about historical agriculture and coastal trade routes. ", 25);
        $sourceDoc = $padding . "Municipal solid waste governance in urban Kenya depends on decentralizing collection vehicles, enforcing statutory NEMA penalties, and expanding community recycling programs.";

        $paraphrasedSeg = [
            'text' => "Urban Kenya solid waste governance requires decentralizing collection vehicles while enforcing statutory NEMA penalties and community recycling programs."
        ];

        $res = $alignment->alignSegmentAgainstDocument($paraphrasedSeg, $sourceDoc, 6);

        $this->assertNotNull($res);
        $this->assertContains($res['match_category'], ['minor_changes', 'paraphrased']);
        $this->assertGreaterThanOrEqual(42.0, $res['similarity_score']);
    }

    public function test_dynamic_exclusion_filters_recalculate_breakdown(): void
    {
        $preprocessor = new AcademicTextPreprocessor();
        $service = new SimilarityDetectionService($preprocessor);

        $quote = "\"Direct quoted literature passage copied verbatim from an external journal.\"";
        $body = "Original empirical survey findings demonstrate measurable improvements in household waste sorting.";
        $text = $quote . "\n\n" . $body;

        $scan = new PlagiarismScan([
            'content' => $text,
            'exclude_quotes' => true,
            'exclude_references' => true,
            'exclude_citations' => true,
            'min_words_threshold' => 6,
            'exclude_small_matches' => true,
        ]);

        $matches = [
            [
                'id' => 1,
                'start_offset' => 0,
                'end_offset' => mb_strlen($quote),
                'source_domain' => 'journal.org',
                'match_category' => 'identical',
                'is_excluded' => false,
            ],
            [
                'id' => 2,
                'start_offset' => mb_strpos($text, $body),
                'end_offset' => mb_strlen($text),
                'source_domain' => 'example.org',
                'match_category' => 'paraphrased',
                'is_excluded' => false,
            ],
        ];

        $breakdown = $service->calculateDetailedBreakdown($text, $matches, $scan);

        $this->assertContains(1, $breakdown['filtered_out_match_ids']);
        $this->assertContains(2, $breakdown['active_match_ids']);
        $this->assertEquals(0.0, $breakdown['identical_percentage']);
        $this->assertGreaterThan(0.0, $breakdown['paraphrased_percentage']);
    }
}
