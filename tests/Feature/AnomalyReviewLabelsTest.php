<?php

namespace Tests\Feature;

use App\Libraries\ReviewLabels;
use App\Models\AnomalyReviewModel;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\DatabaseTestCase;
use Tests\Support\SignsInToUi;

/**
 * Review labels (`anomaly_reviews.label`, App\Libraries\ReviewLabels): required and validated on
 * both review forms, stored beside the optional comment, shown before it, filterable on the
 * reviewed tab — and the 2026-12-10-000001_AddAnomalyReviewLabel migration.
 *
 * @internal
 */
final class AnomalyReviewLabelsTest extends DatabaseTestCase
{
    use FeatureTestTrait;
    use SignsInToUi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToUi();

        foreach (['anomaly_reviews', 'source_charts', 'anomalies', 'frame_sources', 'source_observations', 'sources', 'frames'] as $table) {
            $this->db()->query("DELETE FROM {$table}");
        }
    }

    /** @return array{0: string, 1: string} [source_id, anomaly_id] */
    private function anomaly(string $type = 'UNKNOWN'): array
    {
        $db    = $this->db();
        $frame = uniqid('', true);
        $db->table('frames')->insert([
            'id' => $frame, 'filename' => 'label_' . uniqid() . '.fits', 'object' => 'M51',
            'obs_time' => '2025-04-16 20:00:00', 'ra_center' => 202.47, 'dec_center' => 47.19, 'fov_deg' => 1.0,
        ]);
        $source = uniqid('', true);
        $db->table('sources')->insert(['id' => $source, 'observation_count' => 1]);
        $id = uniqid('', true);
        $db->table('anomalies')->insert([
            'id' => $id, 'frame_id' => $frame, 'source_id' => $source, 'anomaly_type' => $type,
            'ra' => 202.5, 'dec' => 47.2, 'is_alert' => 1,
        ]);

        return [$source, $id];
    }

    private function groupData(string $sourceId, string $id): string
    {
        return json_encode(['source_id' => $sourceId, 'ids_by_type' => ['UNKNOWN' => [$id]], 'designation' => null]);
    }

    /** @return list<array<string, mixed>> */
    private function reviews(): array
    {
        return $this->db()->table('anomaly_reviews')->get()->getResultArray();
    }

    private function body(string $url): string
    {
        return html_entity_decode($this->get($url)->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function testTheListHasStableUniqueCodesAndKnownKinds(): void
    {
        $this->assertCount(39, ReviewLabels::LABELS);
        foreach (ReviewLabels::LABELS as $code => $label) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $code);
            $this->assertLessThanOrEqual(32, strlen($code), 'Fits anomaly_reviews.label');
            $this->assertContains($label['kind'], [ReviewLabels::KIND_REAL, ReviewLabels::KIND_ARTIFACT, ReviewLabels::KIND_UNCLEAR]);
        }
        $titles = array_column(ReviewLabels::LABELS, 'title');
        $this->assertSame(count($titles), count(array_unique($titles)));

        $options = ReviewLabels::options();
        $this->assertEqualsCanonicalizing(array_keys(ReviewLabels::LABELS), array_keys($options));
        $this->assertSame('edge_artifact', array_key_first($options), 'Alphabetical by Russian title: «Артефакт края кадра…» first');
        $this->assertSame('cluster_core', array_key_last($options), '«Ядро звёздного скопления» last, after «Ядро галактики»');
    }

    public function testReviewWithoutALabelOrWithAnUnknownOneIsRefused(): void
    {
        [$source, $id] = $this->anomaly();

        foreach ([[], ['label' => ''], ['label' => 'not_a_label']] as $extra) {
            $this->post('/ui/anomalies/review', $this->uiForm(['group_data' => [$this->groupData($source, $id)], 'note' => 'x'] + $extra))
                ->assertSessionHas('error');
            $this->post('/ui/charts/review', $this->uiForm(['source_ids' => [$source], 'note' => 'x'] + $extra))
                ->assertSessionHas('error');
        }

        $this->assertSame([], $this->reviews());
    }

    public function testTheLabelIsStoredAndOverwrittenWhileTheCommentIsKept(): void
    {
        [$source, $id] = $this->anomaly();

        $this->post('/ui/anomalies/review', $this->uiForm([
            'group_data' => [$this->groupData($source, $id)], 'label' => 'hot_pixel', 'note' => 'в углу',
        ]))->assertSessionHas('success');
        $this->assertSame(['hot_pixel', 'в углу'], [$this->reviews()[0]['label'], $this->reviews()[0]['note']]);

        $this->post('/ui/charts/review', $this->uiForm(['source_ids' => [$source], 'label' => 'cosmic_ray']))
            ->assertSessionHas('success');
        $this->assertCount(1, $this->reviews());
        $this->assertSame(['cosmic_ray', 'в углу'], [$this->reviews()[0]['label'], $this->reviews()[0]['note']]);
    }

    public function testTheModelRefusesAnUnknownLabel(): void
    {
        [$source] = $this->anomaly();
        $anomalies = $this->db()->table('anomalies')->get()->getResultArray();

        $this->expectException(\InvalidArgumentException::class);
        (new AnomalyReviewModel())->markReviewed($anomalies, 'Hot pixel');
    }

    public function testListsShowTheTitleThenTheCommentAndTheReviewedTabFiltersByLabel(): void
    {
        [$hot, $hotId]       = $this->anomaly();
        [$comet, $cometId]   = $this->anomaly();
        [$legacy, $legacyId] = $this->anomaly();
        $this->post('/ui/anomalies/review', $this->uiForm(['group_data' => [$this->groupData($hot, $hotId)], 'label' => 'hot_pixel', 'note' => 'в углу']));
        $this->post('/ui/anomalies/review', $this->uiForm(['group_data' => [$this->groupData($comet, $cometId)], 'label' => 'comet']));
        $this->post('/ui/anomalies/review', $this->uiForm(['group_data' => [$this->groupData($legacy, $legacyId)], 'label' => 'other', 'note' => 'старая заметка']));
        $this->db()->table('anomaly_reviews')->where('source_id', $legacy)->update(['label' => null]); // a review from before labels

        $done = $this->body('/ui/anomalies?review=done');
        $this->assertStringContainsString('Горячий пиксель — в углу', $done);
        $this->assertStringContainsString('Комета', $done);
        $this->assertStringContainsString('старая заметка', $done);
        $this->assertStringContainsString('<select class="input" name="label" data-autosubmit>', $done);

        $filtered = $this->body('/ui/anomalies?review=done&label=hot_pixel');
        $this->assertStringContainsString($hot, $filtered);
        $this->assertStringNotContainsString($comet, $filtered);
        $this->assertStringNotContainsString($legacy, $filtered);

        $none = $this->body('/ui/anomalies?review=done&label=none');
        $this->assertStringContainsString($legacy, $none);
        $this->assertStringNotContainsString($hot, $none);

        // The filter belongs to the reviewed tab only.
        $this->assertStringNotContainsString('Все метки', $this->body('/ui/anomalies'));

        $this->db()->table('source_charts')->insert(['id' => uniqid('', true), 'source_id' => $hot, 'style' => 'before_after', 'frame_count' => 1]);
        $this->assertStringContainsString('Горячий пиксель — в углу', $this->body('/ui/charts'));
    }

    /**
     * The gallery reads a source's reviews through GROUP_CONCAT: a comment with a line break or
     * a tab stays one caption, and many long comments are not cut at the 1024-byte default.
     */
    public function testChartCaptionsSurviveLineBreaksAndLongComments(): void
    {
        [$source, $id] = $this->anomaly();
        $this->post('/ui/anomalies/review', $this->uiForm([
            'group_data' => [$this->groupData($source, $id)], 'label' => 'other', 'note' => "строка один\nстрока\tдва",
        ]));
        $long = [];
        for ($k = 0; $k < 6; $k++) {
            [$s, $i] = $this->anomaly();
            $this->db()->table('anomalies')->where('id', $i)->update(['source_id' => $source]);
            $long[$k] = 'комментарий ' . $k . ' ' . str_repeat('ж', 200);
            $this->db()->table('anomaly_reviews')->insert([
                'id' => uniqid('', true), 'frame_id' => $this->db()->table('anomalies')->where('id', $i)->get()->getRow()->frame_id,
                'source_id' => $source, 'anomaly_type' => 'UNKNOWN', 'label' => 'noise', 'note' => $long[$k],
            ]);
        }
        $this->db()->table('source_charts')->insert(['id' => uniqid('', true), 'source_id' => $source, 'style' => 'before_after', 'frame_count' => 1]);

        $body = $this->body('/ui/charts');
        $this->assertStringContainsString('Другое (описать в комментарии) — строка один строка два', $body);
        $this->assertStringContainsString('Шум — ' . $long[5], $body);
    }

    public function testBothReviewFormsOfferTheLabelsWithAPlaceholder(): void
    {
        [$source] = $this->anomaly();
        $this->db()->table('source_charts')->insert(['id' => uniqid('', true), 'source_id' => $source, 'style' => 'before_after', 'frame_count' => 1]);

        foreach (['/ui/anomalies', '/ui/charts'] as $url) {
            $body = $this->body($url);
            $this->assertStringContainsString('<option value="" disabled selected>Что на кадре…</option>', $body, $url);
            $this->assertStringContainsString('<option value="hot_pixel">Горячий пиксель</option>', $body, $url);
            $this->assertStringContainsString('placeholder="Комментарий (необязательно)"', $body, $url);
        }
    }

    public function testMigrationDownDropsTheColumnAndUpRestoresIt(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-10-000001_AddAnomalyReviewLabel.php';
        $migration = new \App\Database\Migrations\AddAnomalyReviewLabel(\Config\Database::forge($this->db()));

        try {
            $migration->down();
            $this->db()->resetDataCache();
            $this->assertFalse($this->db()->fieldExists('label', 'anomaly_reviews'));
        } finally {
            $migration->up();
            $this->db()->resetDataCache();
        }

        $this->assertTrue($this->db()->fieldExists('label', 'anomaly_reviews'));
        $indexes = array_keys($this->db()->getIndexData('anomaly_reviews'));
        $this->assertContains('idx_anomaly_reviews_label', $indexes);

        $migration->up(); // and again over a migrated schema
        $this->db()->resetDataCache();
        $this->assertTrue($this->db()->fieldExists('label', 'anomaly_reviews'));
    }
}
