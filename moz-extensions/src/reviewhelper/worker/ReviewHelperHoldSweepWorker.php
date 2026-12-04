<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Publishes held revisions that Review Helper hasn't reviewed in time.
 *
 * A single trigger queues this sweep every minute, rather than each held
 * revision queueing its own timeout. The taskmaster can't run a task later
 * than it was queued, and new tasks from the trigger run at default priority,
 * ahead of the bulk merge conflict checks. Sweeping also publishes any held
 * revision whose review request was lost.
 *
 * Once Review Helper has posted findings the revision waits on the author
 * instead, so this only publishes revisions still waiting for the review. It
 * runs even if the hold has since been disabled, so turning the hold off never
 * strands a revision in draft.
 */
final class ReviewHelperHoldSweepWorker extends PhabricatorWorker {

  // A fixed PHID lets every caller find the trigger, and the unique key on it
  // stops concurrent callers from creating a second one.
  const TRIGGER_PHID = 'PHID-TRIG-reviewhelperholdsweep';

  const SWEEP_PERIOD = 60;

  // How far past the timeout the sweep looks for overdue revisions. Holds only
  // start within a day of a revision's creation, so this leaves the sweep days
  // to catch up if the daemons stop.
  const LOOKBACK = 604800; // 7 days

  /**
   * Creates the trigger that queues this sweep, if it doesn't exist yet.
   */
  public function getMaximumRetryCount() {
    // The trigger queues a fresh sweep every minute, so retrying a failed one
    // would only pile up tasks.
    return 0;
  }

  public static function ensureTrigger(): void {
    $trigger = id(new PhabricatorWorkerTriggerQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs(array(self::TRIGGER_PHID))
      ->executeOne();
    if ($trigger) {
      return;
    }

    $clock = new PhabricatorMetronomicTriggerClock(
      array('period' => self::SWEEP_PERIOD));

    $action = new PhabricatorScheduleTaskTriggerAction(
      array(
        'class' => __CLASS__,
        'data' => array(),
        'options' => array('priority' => self::PRIORITY_DEFAULT),
      ));

    try {
      id(new PhabricatorWorkerTrigger())
        ->setPHID(self::TRIGGER_PHID)
        ->setClock($clock)
        ->setAction($action)
        ->save();
    } catch (AphrontDuplicateKeyQueryException $ex) {
      // Another edit created the trigger first.
      return;
    }
  }

  protected function doWork() {
    $now = PhabricatorTime::getNow();
    $timeout = PhabricatorEnv::getEnvConfig('reviewhelper.draft-hold.timeout');

    // A revision is held no earlier than it was created, so one created less
    // than the timeout ago can't be overdue yet.
    $newest = $now - $timeout;

    $revisions = id(new DifferentialRevisionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withStatuses(array(DifferentialRevisionStatus::DRAFT))
      ->withCreatedEpochBetween($newest - self::LOOKBACK, $newest)
      ->execute();

    foreach ($revisions as $revision) {
      if (!self::isOverdue($revision, $now, $timeout)) {
        continue;
      }

      self::publishOverdueRevision($revision);
    }
  }

  /**
   * Publishes one overdue revision, logging any failure so that it doesn't
   * stop the sweep from publishing the rest.
   */
  private static function publishOverdueRevision(
    DifferentialRevision $revision): void {

    try {
      ReviewHelperDraftHold::publishHeldRevision(
        $revision,
        ReviewHelperReleaseHoldTransaction::REASON_TIMEOUT);
    } catch (Exception $ex) {
      MozLogger::log(
        'Failed to publish revision held for AI review',
        'reviewhelper.draft-hold.sweep-error',
        array('Fields' => array(
          'revision_id' => $revision->getID(),
          'error' => $ex->getMessage(),
        )));
    }
  }

  private static function isOverdue(
    DifferentialRevision $revision,
    int $now,
    int $timeout): bool {

    if (!ReviewHelperDraftHold::isWaitingForReview($revision)) {
      return false;
    }

    return ReviewHelperDraftHold::getHeldAt($revision) + $timeout <= $now;
  }

}
