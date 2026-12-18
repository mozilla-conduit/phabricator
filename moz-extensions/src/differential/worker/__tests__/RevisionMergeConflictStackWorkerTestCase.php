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

  public function testTaskQueuesChecksOfTheStack() {
    $author = $this->generateNewTestUser();
    $parent_phid = $this->newRevision($author);
    $child_phid = $this->newRevision($author, array($parent_phid));

    $expect = array(
      'with the revision' => array(true, array($parent_phid, $child_phid)),
      'without the revision' => array(false, array($child_phid)),
    );
    $last_id = 0;
    foreach ($expect as $label => $case) {
      list($include_self, $checked_phids) = $case;

      id(new RevisionMergeConflictStackWorker(
        array(
          'revisionPHID' => $parent_phid,
          'includeSelf' => $include_self,
        )))
        ->executeTask();

      $checks = id(new PhabricatorWorkerActiveTask())->loadAllWhere(
        'taskClass = %s AND id > %d',
        'RevisionMergeConflictWorker',
        $last_id);
      $last_id = max(mpull($checks, 'getID'));

      $queued_phids = array_values(mpull($checks, 'getObjectPHID'));
      sort($checked_phids);
      sort($queued_phids);
      $this->assertEqual(
        $checked_phids,
        $queued_phids,
        pht('A task %s should queue the checks of the stack.', $label));
    }
  }

  public function testEditQueuesTheTask() {
    $author = $this->generateNewTestUser();
    $repository = PhabricatorRepository::initializeNewRepository($author)
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->setName('Test Repository')
      ->save();

    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig(MergeConflictConfigOptions::OPTION_ENABLED, true);
    $env->overrideEnvConfig(
      MergeConflictConfigOptions::OPTION_REPOSITORIES,
      array($repository->getPHID()));

    $parent_phid = $this->newRevision(
      $author,
      array(),
      $repository->getPHID());
    $child_phid = $this->newRevision(
      $author,
      array(),
      $repository->getPHID());
    $this->editRevision(
      $author,
      $child_phid,
      array(
        array('type' => 'parents.set', 'value' => array($parent_phid)),
      ));

    $this->assertEqual(
      array(
        array('revisionPHID' => $parent_phid, 'includeSelf' => false),
        array('revisionPHID' => $child_phid, 'includeSelf' => false),
        // Setting the parent of a revision also edits the parent.
        array('revisionPHID' => $parent_phid, 'includeSelf' => true),
        array('revisionPHID' => $child_phid, 'includeSelf' => true),
      ),
      $this->loadTaskData('RevisionMergeConflictStackWorker'),
      pht(
        'An edit with a new diff should queue a task without the revision, '.
        'and an edit of the stack a task with the revision.'));

    $revisions = id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withPHIDs(array($parent_phid, $child_phid))
      ->execute();
    $diff_phids = mpull($revisions, 'getActiveDiffPHID', 'getPHID');
    $this->assertEqual(
      array(
        array(
          'revisionPHID' => $parent_phid,
          'diffPHID' => $diff_phids[$parent_phid],
        ),
        array(
          'revisionPHID' => $child_phid,
          'diffPHID' => $diff_phids[$child_phid],
        ),
      ),
      $this->loadTaskData('RevisionMergeConflictWorker'),
      pht(
        'An edit with a new diff should queue the check of the revision '.
        'for that diff.'));
  }

  private function loadTaskData($task_class) {
    $tasks = id(new PhabricatorWorkerActiveTask())->loadAllWhere(
      'taskClass = %s',
      $task_class);

    $data = array();
    foreach (msort($tasks, 'getID') as $task) {
      $data[] = id(new PhabricatorWorkerTaskData())
        ->load($task->getDataID())
        ->getData();
    }
    return $data;
  }

  private function newRevision(
    PhabricatorUser $author,
    array $parent_phids = array(),
    $repository_phid = null) {

    $raw_diff = <<<EODIFF
diff --git a/file b/file
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/file
@@ -0,0 +1 @@
+line
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);
    $diff = DifferentialDiff::newFromRawChanges($author, $changes)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();

    $xactions = array(
      array('type' => 'update', 'value' => $diff->getPHID()),
      array('type' => 'title', 'value' => pht('A revision')),
      array('type' => 'testPlan', 'value' => pht('None')),
      array('type' => 'parents.set', 'value' => $parent_phids),
    );
    if ($repository_phid) {
      $xactions[] = array(
        'type' => 'repositoryPHID',
        'value' => $repository_phid,
      );
    }

    $result = $this->editRevision($author, null, $xactions);
    return $result['object']['phid'];
  }

  private function editRevision(
    PhabricatorUser $actor,
    $revision_phid,
    array $xactions) {

    return id(new ConduitCall(
      'differential.revision.edit',
      array(
        'objectIdentifier' => $revision_phid,
        'transactions' => $xactions,
      )))
      ->setUser($actor)
      ->execute();
  }

}
