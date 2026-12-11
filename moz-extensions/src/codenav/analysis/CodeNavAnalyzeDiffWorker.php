<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Analyzes a diff for code navigation and stores the result (see
 * @{class:CodeNavDiffAnalysisEngine}).
 *
 * Queued when a diff is attached to a revision (see
 * `DifferentialTransactionEditor`), when a revision whose diffs have no
 * analysis yet is viewed, and by `bin/differential codenav-analyze`.
 *
 * Task data: `diffID`, and `force` to analyze again even if a result in the
 * current format exists.
 */
final class CodeNavAnalyzeDiffWorker extends PhabricatorWorker {

  // How long a diff queued from a page view isn't queued again.
  const QUEUE_DEBOUNCE = 600;

  // Failures are retried a few times, since most are temporary, e.g. the
  // analyzer being replaced during a deploy. A file that makes the analyzer
  // fail only fails itself (see @{class:CodeNavDiffAnalysisEngine}).
  const MAX_RETRIES = 3;

  public function getMaximumRetryCount() {
    return self::MAX_RETRIES;
  }

  public function getWaitBeforeRetry(PhabricatorWorkerTask $task) {
    return 300 * ($task->getFailureCount() + 1);
  }

  /**
   * Whether diffs in a repository are analyzed.
   */
  public static function isEnabledForRepository(
    ?PhabricatorRepository $repository
  ) {
    if (!$repository) {
      return false;
    }
    $enabled = PhabricatorEnv::getEnvConfig('codenav.analysis-repositories');
    if (!is_array($enabled) || !$enabled) {
      return false;
    }
    $keys = array(
      $repository->getPHID(),
      $repository->getCallsign(),
      $repository->getRepositorySlug(),
    );
    foreach ($keys as $key) {
      if (phutil_nonempty_string($key) && in_array($key, $enabled, true)) {
        return true;
      }
    }
    return false;
  }

  /**
   * Queue the analysis of a diff, e.g. one just attached to a revision.
   */
  public static function queueDiff($diff_id, $force = false) {
    self::scheduleTask(
      __CLASS__,
      array(
        'diffID' => (int)$diff_id,
        'force' => (bool)$force,
      ),
      array(
        // Bulk priority, so a tall stack being submitted doesn't delay mail
        // or Herald.
        'priority' => self::PRIORITY_BULK,
      ));
  }

  /**
   * Queue diffs found without an analysis when a page is viewed, at most
   * once in a while each, so every page view doesn't queue them again.
   *
   * @param list<int> $diff_ids
   */
  public static function queueMissing(array $diff_ids) {
    if (!$diff_ids) {
      return;
    }
    $cache = PhabricatorCaches::getMutableStructureCache();
    $keys = array();
    foreach ($diff_ids as $diff_id) {
      $keys[$diff_id] =
        'codenav.queued:'.CodeNavDiffSummary::FORMAT.':'.$diff_id;
    }
    $queued = $cache->getKeys($keys);

    // Page views are often GET requests, which may not write, but queueing
    // a task is safe without a CSRF check: it only analyzes a diff the
    // viewer can see, at most once in a while.
    $unguarded = AphrontWriteGuard::beginScopedUnguardedWrites();
    $writes = array();
    foreach ($keys as $diff_id => $key) {
      if (isset($queued[$key])) {
        continue;
      }
      self::queueDiff($diff_id);
      $writes[$key] = true;
    }
    if ($writes) {
      $cache->setKeys($writes, self::QUEUE_DEBOUNCE);
    }
  }

  /**
   * Queue a diff being viewed if it has no analysis, e.g. because it was
   * uploaded before analysis was turned on, or its analysis expired (see
   * @{class:CodeNavAnalysisGarbageCollector}).
   */
  public static function queueIfMissing($diff_id) {
    $summaries = CodeNavAnalysisStorage::loadSummaries(array($diff_id));
    if (!isset($summaries[$diff_id])) {
      self::queueMissing(array($diff_id));
    }
  }

  protected function doWork() {
    $data = $this->getTaskData();
    $diff_id = (int)idx($data, 'diffID');
    $viewer = PhabricatorUser::getOmnipotentUser();

    $diff = id(new DifferentialDiffQuery())
      ->setViewer($viewer)
      ->withIDs(array($diff_id))
      ->executeOne();
    if (!$diff) {
      throw new PhabricatorWorkerPermanentFailureException(
        pht('Diff "%s" does not exist.', $diff_id));
    }

    $repository = null;
    if ($diff->getRevisionID()) {
      $revision = id(new DifferentialRevisionQuery())
        ->setViewer($viewer)
        ->withIDs(array($diff->getRevisionID()))
        ->executeOne();
      if ($revision) {
        $repository = CodeNavContext::loadRepository($viewer, $revision);
      }
    }

    // Checked again here, so turning the feature off stops queued work.
    if (!self::isEnabledForRepository($repository)) {
      return;
    }

    // One analysis of a diff at a time, so two tasks for it, e.g. one
    // queued when it was uploaded and one from "codenav-analyze", don't
    // overwrite each other's result.
    $lock = PhabricatorGlobalLock::newLock(
      'codenav.analyze',
      array('diffID' => $diff_id));
    try {
      $lock->lock(0);
    } catch (PhutilLockException $ex) {
      throw new PhabricatorWorkerYieldException(60);
    }

    try {
      $summary = $this->analyzeDiff($diff, $repository, idx($data, 'force'));
    } finally {
      $lock->unlock();
    }

    if ($summary) {
      MozLogger::log(
        'Code navigation analysis finished',
        'codenav.analysis.done',
        array('Fields' => array(
          'diffID' => $diff_id,
          'status' => $summary->getStatus(),
        )));
    }
  }

  /**
   * @return CodeNavDiffSummary|null The new summary, or null if the diff
   *   already had one.
   */
  private function analyzeDiff(
    DifferentialDiff $diff,
    ?PhabricatorRepository $repository,
    $force
  ) {
    $diff_id = (int)$diff->getID();
    $existing = CodeNavAnalysisStorage::loadSummaries(array($diff_id));
    if (!$force && isset($existing[$diff_id])) {
      return null;
    }

    $engine = new CodeNavDiffAnalysisEngine($diff, $repository);
    try {
      return $engine->analyzeAndStore();
    } catch (Throwable $ex) {
      MozLogger::log(
        'Code navigation analysis failed',
        'codenav.analysis.error',
        array('Fields' => array(
          'diffID' => $diff_id,
          'error' => $ex->getMessage(),
        )));

      $task = $this->getCurrentWorkerTask();
      $failures = $task ? (int)$task->getFailureCount() : self::MAX_RETRIES;
      if ($failures < self::MAX_RETRIES) {
        // The task queue retries exceptions, not other errors.
        if (!($ex instanceof Exception)) {
          $ex = new Exception($ex->getMessage(), 0, $ex);
        }
        throw $ex;
      }

      // The last try: store the failure, so the diff isn't analyzed again
      // unless that is forced. A result from an earlier analysis is kept.
      // The error goes to the log, not to users.
      if (!isset($existing[$diff_id])) {
        CodeNavAnalysisStorage::write(
          $diff,
          CodeNavDiffSummary::newWithStatus(
            CodeNavDiffSummary::STATUS_FAILED,
            get_class($ex)),
          array());
      }
      throw new PhabricatorWorkerPermanentFailureException(
        pht('Analyzing diff "%s" failed.', $diff_id));
    }
  }
}
