<?php

namespace App\Libraries;

/**
 * The labels an operator picks when marking an anomaly reviewed (`anomaly_reviews.label`): what
 * the detection actually was. The one home of the list — the review forms, their validation and
 * every place a label is shown read it from here.
 *
 * The codes are the classes a real/bogus classifier will be trained on, so they are stable:
 * never rename or remove one, only add. A title may be reworded. `kind` groups them for that
 * classifier: `real` (a real object or event in the sky, interesting or not), `artifact` (made by
 * the instrument, the processing or the weather) or `unclear`.
 */
final class ReviewLabels
{
    public const KIND_REAL     = 'real';
    public const KIND_ARTIFACT = 'artifact';
    public const KIND_UNCLEAR  = 'unclear';

    /** @var array<string, array{title: string, kind: string}> code => title (as shown) and kind */
    public const LABELS = [
        // Real
        'asteroid'                => ['title' => 'Астероид', 'kind' => self::KIND_REAL],
        'comet'                   => ['title' => 'Комета', 'kind' => self::KIND_REAL],
        'moving_unknown'          => ['title' => 'Движущийся объект, не опознан', 'kind' => self::KIND_REAL],
        'variable_star'           => ['title' => 'Переменная звезда', 'kind' => self::KIND_REAL],
        'supernova'               => ['title' => 'Сверхновая', 'kind' => self::KIND_REAL],
        'transient_other'         => ['title' => 'Другой транзиент (новая, вспышка)', 'kind' => self::KIND_REAL],
        'high_proper_motion_star' => ['title' => 'Звезда с большим собственным движением', 'kind' => self::KIND_REAL],
        'star_uncatalogued'       => ['title' => 'Реальная звезда, нет в каталогах', 'kind' => self::KIND_REAL],
        'star_catalog_mismatch'   => ['title' => 'Звезда из каталога, не сопоставилась', 'kind' => self::KIND_REAL],
        'star_blend'              => ['title' => 'Тесная пара, слившиеся звёзды', 'kind' => self::KIND_REAL],
        'galaxy_knot'             => ['title' => 'Деталь галактики (HII-область, звёздный узел)', 'kind' => self::KIND_REAL],
        'galaxy_nucleus'          => ['title' => 'Ядро галактики', 'kind' => self::KIND_REAL],
        'galaxy_faint'            => ['title' => 'Слабая галактика', 'kind' => self::KIND_REAL],
        'nebula_detail'           => ['title' => 'Деталь туманности', 'kind' => self::KIND_REAL],
        'cluster_core'            => ['title' => 'Ядро звёздного скопления', 'kind' => self::KIND_REAL],
        'satellite'               => ['title' => 'Спутник, космический мусор', 'kind' => self::KIND_REAL],
        'aircraft'                => ['title' => 'Самолёт', 'kind' => self::KIND_REAL],
        'meteor'                  => ['title' => 'Метеор', 'kind' => self::KIND_REAL],
        // Artifact
        'hot_pixel'           => ['title' => 'Горячий пиксель', 'kind' => self::KIND_ARTIFACT],
        'cosmic_ray'          => ['title' => 'Космическая частица', 'kind' => self::KIND_ARTIFACT],
        'sensor_defect'       => ['title' => 'Дефект сенсора (колонка, строка, засветка усилителя)', 'kind' => self::KIND_ARTIFACT],
        'saturation_bleed'    => ['title' => 'Насыщение, растекание заряда', 'kind' => self::KIND_ARTIFACT],
        'diffraction_spike'   => ['title' => 'Дифракционный луч', 'kind' => self::KIND_ARTIFACT],
        'bright_star_halo'    => ['title' => 'Ореол яркой звезды', 'kind' => self::KIND_ARTIFACT],
        'optical_ghost'       => ['title' => 'Блик, внутреннее отражение', 'kind' => self::KIND_ARTIFACT],
        'dust_donut'          => ['title' => 'Тень пылинки (бублик)', 'kind' => self::KIND_ARTIFACT],
        'star_residual'       => ['title' => 'Остаток вычитания звезды', 'kind' => self::KIND_ARTIFACT],
        'misalignment'        => ['title' => 'Ошибка совмещения с опорными кадрами', 'kind' => self::KIND_ARTIFACT],
        'background_gradient' => ['title' => 'Неравномерный фон, градиент, засветка', 'kind' => self::KIND_ARTIFACT],
        'edge_artifact'       => ['title' => 'Артефакт края кадра (кома, виньетирование)', 'kind' => self::KIND_ARTIFACT],
        'tracking_error'      => ['title' => 'Смаз, двоение звёзд (ведение)', 'kind' => self::KIND_ARTIFACT],
        'clouds'              => ['title' => 'Облака, дымка', 'kind' => self::KIND_ARTIFACT],
        'noise'               => ['title' => 'Шум', 'kind' => self::KIND_ARTIFACT],
        'wcs_error'           => ['title' => 'Ошибка астрометрии (сдвиг координат)', 'kind' => self::KIND_ARTIFACT],
        'photometry_error'    => ['title' => 'Ошибка фотометрии (ложное изменение блеска)', 'kind' => self::KIND_ARTIFACT],
        'bad_frame'           => ['title' => 'Плохой кадр целиком', 'kind' => self::KIND_ARTIFACT],
        'empty'               => ['title' => 'Пусто, ничего не видно', 'kind' => self::KIND_ARTIFACT],
        // Unclear
        'unclear' => ['title' => 'Не ясно', 'kind' => self::KIND_UNCLEAR],
        'other'   => ['title' => 'Другое (описать в комментарии)', 'kind' => self::KIND_UNCLEAR],
    ];

    public static function isValid(?string $code): bool
    {
        return $code !== null && isset(self::LABELS[$code]);
    }

    /** The title shown for a code; an unknown code (or none) shows as itself / null. */
    public static function title(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return self::LABELS[$code]['title'] ?? $code;
    }

    public static function kind(?string $code): ?string
    {
        return $code === null ? null : (self::LABELS[$code]['kind'] ?? null);
    }

    /**
     * code => title, alphabetically by title — the dropdown's one flat list.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $titles = array_map(static fn (array $l): string => $l['title'], self::LABELS);

        if (class_exists(\Collator::class)) {
            $collator = new \Collator('ru_RU');
            uasort($titles, static fn (string $a, string $b): int => (int) $collator->compare($a, $b));
        } else {
            uasort($titles, static fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)));
        }

        return $titles;
    }
}
