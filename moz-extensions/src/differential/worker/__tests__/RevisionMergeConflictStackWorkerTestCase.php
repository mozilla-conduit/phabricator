<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class RevisionMergeConflictStackWorkerTestCase
  extends PhabricatorTestCase {

  const REVISION_PHID = 'PHID-DREV-aaaaaaaaaaaaaaaaaaaa';

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testQueueStackChecksQueuesATask() {
    RevisionMergeConflictStackWorker::queueStackChecks(
      self::REVISION_PHID,
      true);

    $task = id(new PhabricatorWorkerActiveTask())->loadOneWhere(
      'taskClass = %s',
      'RevisionMergeConflictStackWorker');
    $this->assertEqual(
      array(
        self::REVISION_PHID,
        PhabricatorWorker::PRIORITY_DEFAULT,
        array('revisionPHID' => self::REVISION_PHID, 'includeSelf' => true),
      ),
      array(
        $task->getObjectPHID(),
        (int)$task->getPriority(),
        id(new PhabricatorWorkerTaskData())
          ->load($task->getDataID())
          ->getData(),
      ),
      pht('The task should have the revision, the priority and the data.'));
  }

  public function testTaskRunsForARevisionThatIsGone() {
    PhabricatorWorker::setRunAllTasksInProcess(true);
    try {
      RevisionMergeConflictStackWorker::queueStackChecks(
        self::REVISION_PHID,
        true);
      RevisionMergeConflictStackWorker::queueStackChecks(
        self::REVISION_PHID,
        false);
    } finally {
      PhabricatorWorker::setRunAllTasksInProcess(false);
    }

    $tasks = id(new PhabricatorWorkerArchiveTask())->loadAllWhere(
      'taskClass = %s',
      'RevisionMergeConflictStackWorker');
    $this->assertEqual(
      array(
        PhabricatorWorkerArchiveTask::RESULT_SUCCESS,
        PhabricatorWorkerArchiveTask::RESULT_SUCCESS,
      ),
      array_values(array_map('intval', mpull($tasks, 'getResult'))),
      pht('Both tasks should succeed without a revision to check.'));
  }

}
