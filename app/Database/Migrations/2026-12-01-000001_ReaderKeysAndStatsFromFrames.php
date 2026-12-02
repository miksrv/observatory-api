<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Read-only API clients and statistics straight from `frames` (1.7.0):
 *
 *  - `pipelines.role`: `pipeline` (an observatory-pipeline instance, as before) or `reader` — a
 *    read-only client such as the astronomy portal, allowed only `GET /frames`, `GET /frames/{id}`
 *    and `GET /stats/*` (see ApiKeyFilter) and left out of everything the web UI shows about
 *    pipelines.
 *  - `object_stats` is dropped: it was only ever incremented, so deleting a frame or re-registering
 *    one under another object or filter left it wrong. StatsController aggregates `frames` instead
 *    (FrameStats). The new `(object, obs_time)` index serves the one-object queries
 *    (`GET /stats/objects/{object}`, `GET /frames?object=`); the all-objects and nights statistics
 *    read every light frame either way, fine at the archive's size with the portal's day-long cache.
 *
 * up() can be run again after a partial failure (MariaDB DDL is not transactional): the column and
 * the index are added only when missing.
 *
 * down() revokes every reader key first — without `role` the key would pass as a full pipeline
 * key — then puts `object_stats` back, rebuilt from every frame with an object (all frame types,
 * as `recalculate:object-stats` did).
 */
class ReaderKeysAndStatsFromFrames extends Migration
{
    public function up(): void
    {
        // fieldExists() answers from a per-connection cache: read the schema as it is now
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('role', 'pipelines')) {
            $this->forge->addColumn('pipelines', [
                'role' => [
                    'type'       => 'ENUM',
                    'constraint' => ['pipeline', 'reader'],
                    'null'       => false,
                    'default'    => 'pipeline',
                    'after'      => 'name',
                ],
            ]);
        }

        if (! array_key_exists('idx_frames_object_obs_time', $this->db->getIndexData('frames'))) {
            $this->forge->addKey(['object', 'obs_time'], false, false, 'idx_frames_object_obs_time');
            $this->forge->processIndexes('frames');
        }

        $this->forge->dropTable('object_stats', true);
    }

    public function down(): void
    {
        // Without `role` a reader key would authenticate as a pipeline: switch them off first
        $this->db->table('pipelines')
            ->where('role', 'reader')
            ->where('revoked_at', null)
            ->update(['revoked_at' => gmdate('Y-m-d H:i:s')]);

        $this->forge->addField([
            'id'                 => ['type' => 'CHAR', 'constraint' => 24],
            'object'             => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => false],
            'filter'             => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'frame_count'        => ['type' => 'INT', 'default' => 0, 'null' => false],
            'total_exposure_sec' => ['type' => 'FLOAT', 'default' => 0, 'null' => false],
            'first_obs_time'     => ['type' => 'DATETIME', 'null' => true],
            'last_obs_time'      => ['type' => 'DATETIME', 'null' => true],
            'avg_fwhm'           => ['type' => 'FLOAT', 'null' => true],
            'avg_airmass'        => ['type' => 'FLOAT', 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true, 'default' => null],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true, 'default' => null],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('object', false, false, 'idx_objstats_object');
        $this->forge->addKey('filter', false, false, 'idx_objstats_filter');
        $this->forge->addKey(['object', 'filter'], false, false, 'idx_objstats_object_filter');
        $this->forge->createTable('object_stats', true);

        $this->db->query('ALTER TABLE `object_stats` MODIFY `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP');
        $this->db->query('ALTER TABLE `object_stats` MODIFY `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

        // Rebuild from frames, as `recalculate:object-stats` did (every frame with an object, any type)
        $this->db->query(
            'INSERT INTO `object_stats` (id, object, filter, frame_count, total_exposure_sec, first_obs_time, last_obs_time, avg_fwhm, avg_airmass)'
            . " SELECT SUBSTRING(MD5(CONCAT(object, '|', IFNULL(filter, ''))), 1, 24), object, filter, COUNT(*),"
            . ' COALESCE(SUM(exptime), 0), MIN(obs_time), MAX(obs_time), AVG(qc_fwhm_median), AVG(airmass)'
            . " FROM `frames` WHERE object IS NOT NULL AND object <> '' GROUP BY object, filter"
        );

        $this->forge->dropKey('frames', 'idx_frames_object_obs_time', false);

        $this->forge->dropColumn('pipelines', 'role');
    }
}
