<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Queues the merge conflict checks of the revisions stacked above a revision,
 * and of the revision itself with `includeSelf`.
 *
 * Queueing those checks takes several queries per revision of the stack, so
 * an edit queues this task and does not wait for the queries.
 *
 * Task data: `revisionPHID` (required), `includeSelf` (required).
 */
final class RevisionMergeConflictStackWorker extends PhabricatorWorker {

  public function getMaximumRetryCount() {
    return 2;
  }

  public static function queueStackChecks(
    string $revision_phid,
    bool $include_self): void {

    self::scheduleTask(
      __CLASS__,
      array(
        'revisionPHID' => $revision_phid,
        'includeSelf' => $include_self,
      ),
      array('objectPHID' => $revision_phid));
  }

  protected function doWork() {
    $viewer = PhabricatorUser::getOmnipotentUser();
    $revision_phids = array($this->getTaskDataValue('revisionPHID'));

    if ($this->getTaskDataValue('includeSelf')) {
      RevisionMergeConflictWorker::queueChecks($viewer, $revision_phids);
    } else {
      RevisionMergeConflictWorker::queueDescendantChecks(
        $viewer,
        $revision_phids);
    }
  }

}
