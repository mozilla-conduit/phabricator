<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Deletes the stored analysis of diffs nobody is likely to look at again:
 * diffs of revisions without activity for the retention period (30 days by
 * default), and diffs replaced by a newer diff that long ago. Analyses are
 * about 1.5 times the size of the files they cover, and would otherwise
 * grow forever.
 *
 * Nothing is lost: a diff's analysis only depends on the diff, and viewing
 * a revision, or clicking a name in one of its diffs, analyzes the diff
 * again (see @{method:CodeNavAnalyzeDiffWorker::queueIfMissing}).
 *
 * The retention period is set with `bin/garbage set-policy`.
 */
final class CodeNavAnalysisGarbageCollector
  extends PhabricatorGarbageCollector {

  const COLLECTORCONST = 'codenav.analysis';

  // Diffs looked at per call. Analyses are stored as diff properties, which
  // are only indexed by diff, so the collector walks through the diffs by
  // ID instead of searching the properties.
  const DIFFS_PER_STEP = 1000;

  // Where this cycle of collection is. Each cycle walks through all diffs.
  private $cursor = 0;

  public function getCollectorName() {
    return pht('Code Navigation Analyses');
  }

  public function getDefaultRetentionPolicy() {
    return phutil_units('30 days in seconds');
  }

  protected function collectGarbage() {
    $diff_table = new DifferentialDiff();
    $conn = $diff_table->establishConnection('w');
    $epoch = $this->getGarbageEpoch();
    $first = $this->cursor;
    $last = $first + self::DIFFS_PER_STEP;

    // A diff without a revision has none any more: it was destroyed. The
    // primary key keeps each step a range of diffs, however big the table.
    $rows = queryfx_all(
      $conn,
      'SELECT d.id FROM %R d FORCE INDEX (PRIMARY)
        JOIN %R p ON p.diffID = d.id AND p.name = %s
        LEFT JOIN %R r ON r.id = d.revisionID
        WHERE d.id > %d AND d.id <= %d
          AND (r.id IS NULL
            OR r.dateModified < %d
            OR EXISTS (
              SELECT 1 FROM %R newer
                WHERE newer.revisionID = d.revisionID
                  AND newer.id > d.id
                  AND newer.dateCreated < %d))',
      $diff_table,
      new DifferentialDiffProperty(),
      CodeNavAnalysisStorage::SUMMARY,
      new DifferentialRevision(),
      $first,
      $last,
      $epoch,
      $diff_table,
      $epoch);
    CodeNavAnalysisStorage::deleteForDiffs(ipull($rows, 'id'));

    $max = queryfx_one($conn, 'SELECT MAX(id) AS id FROM %R', $diff_table);
    if ($last >= (int)idx($max, 'id')) {
      $this->cursor = 0;
      return false;
    }
    $this->cursor = $last;
    return true;
  }
}
