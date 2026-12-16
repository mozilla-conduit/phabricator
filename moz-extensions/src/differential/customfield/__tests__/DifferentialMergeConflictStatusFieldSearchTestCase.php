<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialMergeConflictStatusFieldSearchTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testVerdictQueriesDoNotGrowWithStack() {
    $author = $this->generateNewTestUser();
    $repository = $this->newRepository();
    $env = $this->configure($repository);

    $short = $this->newStackWithVerdicts($author, $repository, 2);
    $long = $this->newStackWithVerdicts($author, $repository, 4);
    $this->countSearchQueries($author, $short);

    $short_queries = $this->countFieldQueries($env, $author, $short);
    $long_queries = $this->countFieldQueries($env, $author, $long);

    $result = $this->search($author, $long);
    foreach ($result['data'] as $revision) {
      $status = $revision['fields']['merge.conflict.status'];
      $this->assertEqual('clean', $status['status']);
      $this->assertEqual(false, $status['isStale']);
    }
    $this->assertEqual($short_queries, $long_queries);
  }

  public function testVerdictsStaleAfterUpdate() {
    $author = $this->generateNewTestUser();
    $repository = $this->newRepository();
    $env = $this->configure($repository);
    $stack = $this->newStackWithVerdicts($author, $repository, 2);
    $this->editRevision($author, head($stack), array(
      array(
        'type' => 'update',
        'value' => $this->newDiff($author, $repository)->getPHID(),
      ),
    ));

    PhabricatorCaches::destroyRequestCache();
    $statuses = $this->loadStatuses($author, $stack);
    foreach ($stack as $revision) {
      $this->assertEqual(
        true,
        $statuses[$revision->getPHID()]['isStale'],
        pht('A verdict checked against an old diff of the stack is stale.'));
    }
  }

  public function testVerdictWithMissingCheckedDiffIsStale() {
    $author = $this->generateNewTestUser();
    $repository = $this->newRepository();
    $env = $this->configure($repository);
    $revision = $this->newRevision($author, $repository, array());
    $diff = $revision->getActiveDiff();
    id(new DifferentialMergeConflictStatusField())->writeStatusForObject(
      $revision->getPHID(),
      DifferentialMergeConflictStatusField::newStatusValue(
        array('status' => DifferentialMergeConflictStatusField::STATUS_CLEAN),
        $diff,
        array('PHID-DIFF-missingmissingmissing', $diff->getPHID()),
        PhabricatorTime::getNow()));

    PhabricatorCaches::destroyRequestCache();
    $statuses = $this->loadStatuses($author, array($revision));
    $this->assertEqual(true, $statuses[$revision->getPHID()]['isStale']);
  }

  public function testVerdictRedactedForReaderWhoCannotSeeTheStack() {
    $author = $this->generateNewTestUser();
    $reader = $this->generateNewTestUser();
    $repository = $this->newRepository();
    $env = $this->configure($repository);
    $reason = 'Conflicts with the revision below.';
    $stack = $this->newStackWithVerdicts(
      $author,
      $repository,
      2,
      array(
        'status' => DifferentialMergeConflictStatusField::STATUS_CONFLICT,
        'reason' => $reason,
      ));
    list($base, $top) = $stack;
    $this->editRevision($author, $base, array(
      array(
        'type' => 'view',
        'value' => PhabricatorPolicies::POLICY_NOONE,
      ),
    ));

    PhabricatorCaches::destroyRequestCache();
    $author_status = idx($this->loadStatuses($author, $stack), $top->getPHID());
    $reader_status = idx($this->loadStatuses($reader, $stack), $top->getPHID());

    $this->assertEqual($reason, $author_status['reason']);
    $this->assertEqual(
      DifferentialMergeConflictStatusField::newRedactedValue(
        array('reason' => $reason))['reason'],
      $reader_status['reason'],
      pht(
        'A reader who cannot see the stack should get the redacted verdict, '.
        'even after the author was answered in the same request.'));

    PhabricatorCaches::destroyRequestCache();
    $reader_status = idx($this->loadStatuses($reader, $stack), $top->getPHID());
    $this->assertEqual(
      false,
      $reader_status['isStale'],
      pht(
        'A verdict should not be stale because the reader cannot see the '.
        'stack.'));
  }

  public function testVerdictRedactedForReaderWhoCannotSeeTheBaseRevision() {
    $author = $this->generateNewTestUser();
    $reader = $this->generateNewTestUser();
    $repository = $this->newRepository();
    $env = $this->configure($repository);
    $reason = 'Conflicts with the base revision.';

    $base = $this->newRevision($author, $repository, array());
    $revision = $this->newRevision($author, $repository, array());
    $diff = $revision->getActiveDiff();
    id(new DifferentialMergeConflictStatusField())->writeStatusForObject(
      $revision->getPHID(),
      DifferentialMergeConflictStatusField::newStatusValue(
        array(
          'status' => DifferentialMergeConflictStatusField::STATUS_CONFLICT,
          'reason' => $reason,
          'baseRevisionPHID' => $base->getPHID(),
        ),
        $diff,
        array($diff->getPHID()),
        PhabricatorTime::getNow()));
    $this->editRevision($author, $base, array(
      array(
        'type' => 'view',
        'value' => PhabricatorPolicies::POLICY_NOONE,
      ),
    ));

    PhabricatorCaches::destroyRequestCache();
    $revisions = array($revision);
    $author_status = idx(
      $this->loadStatuses($author, $revisions),
      $revision->getPHID());
    $reader_status = idx(
      $this->loadStatuses($reader, $revisions),
      $revision->getPHID());

    $this->assertEqual($reason, $author_status['reason']);
    $this->assertEqual(
      DifferentialMergeConflictStatusField::newRedactedValue(
        array('reason' => $reason))['reason'],
      $reader_status['reason'],
      pht(
        'A reader who cannot see the base revision should get the redacted '.
        'verdict, even after the author was answered in the same request.'));
  }

  private function newRepository() {
    return PhabricatorRepository::initializeNewRepository(
      PhabricatorUser::getOmnipotentUser())
      ->setName(pht('Merge Conflict Search %s', $this->getNextObjectSeed()))
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->save();
  }

  /**
   * Returns the scoped environment, which the caller has to hold in a local so
   * the override survives until the test method returns.
   */
  private function configure(PhabricatorRepository $repository) {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig(MergeConflictConfigOptions::OPTION_ENABLED, true);
    $env->overrideEnvConfig(
      MergeConflictConfigOptions::OPTION_REPOSITORIES,
      array($repository->getPHID()));
    return $env;
  }

  private function loadStatuses(PhabricatorUser $viewer, array $revisions) {
    $result = id(new ConduitCall(
      'differential.revision.search',
      array(
        'constraints' => array(
          'phids' => mpull($revisions, 'getPHID'),
        ),
      )))
      ->setUser($viewer)
      ->execute();

    $statuses = array();
    foreach ($result['data'] as $revision) {
      $statuses[$revision['phid']] =
        $revision['fields']['merge.conflict.status'];
    }
    return $statuses;
  }

  private function editRevision(
    PhabricatorUser $actor,
    DifferentialRevision $revision,
    array $xactions) {

    return id(new ConduitCall(
      'differential.revision.edit',
      array(
        'objectIdentifier' => $revision->getPHID(),
        'transactions' => $xactions,
      )))
      ->setUser($actor)
      ->execute();
  }

  private function newStackWithVerdicts(
    PhabricatorUser $author,
    PhabricatorRepository $repository,
    $size,
    array $result = array(
      'status' => DifferentialMergeConflictStatusField::STATUS_CLEAN,
    )) {

    $field = new DifferentialMergeConflictStatusField();
    $stack = array();
    $stack_diff_phids = array();
    $parents = array();
    for ($ii = 0; $ii < $size; $ii++) {
      $revision = $this->newRevision($author, $repository, $parents);
      $diff = $revision->getActiveDiff();
      $stack_diff_phids[] = $diff->getPHID();
      $field->writeStatusForObject(
        $revision->getPHID(),
        DifferentialMergeConflictStatusField::newStatusValue(
          $result,
          $diff,
          $stack_diff_phids,
          PhabricatorTime::getNow()));

      $stack[] = $revision;
      $parents = array($revision->getPHID());
    }
    return $stack;
  }

  /**
   * Counts the queries the merge conflict field adds to a search, so that the
   * count does not depend on the rest of the search.
   */
  private function countFieldQueries(
    PhabricatorScopedEnv $env,
    PhabricatorUser $viewer,
    array $revisions) {

    $env->overrideEnvConfig(MergeConflictConfigOptions::OPTION_ENABLED, false);
    $without = $this->countSearchQueries($viewer, $revisions);
    $env->overrideEnvConfig(MergeConflictConfigOptions::OPTION_ENABLED, true);
    $with = $this->countSearchQueries($viewer, $revisions);

    return $with - $without;
  }

  private function countSearchQueries(
    PhabricatorUser $viewer,
    array $revisions) {

    PhabricatorCaches::destroyRequestCache();
    $counter = new ArrayObject(array('counting' => true, 'queries' => 0));
    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, $data) use ($counter) {
        if ($counter['counting'] && $event === 'begin' &&
            idx($data, 'type') === 'query') {
          $counter['queries']++;
        }
      });

    $this->search($viewer, $revisions);
    $counter['counting'] = false;

    return $counter['queries'];
  }

  private function search(PhabricatorUser $viewer, array $revisions) {
    PhabricatorCaches::destroyRequestCache();
    return id(new ConduitCall(
      'differential.revision.search',
      array(
        'constraints' => array(
          'phids' => mpull($revisions, 'getPHID'),
        ),
      )))
      ->setUser($viewer)
      ->execute();
  }

  private function newRevision(
    PhabricatorUser $author,
    PhabricatorRepository $repository,
    array $parents) {

    $xactions = array(
      array(
        'type' => 'update',
        'value' => $this->newDiff($author)->getPHID(),
      ),
      array(
        'type' => 'title',
        'value' => pht('Fruit'),
      ),
      array(
        'type' => 'testPlan',
        'value' => pht('Ate it.'),
      ),
      array(
        'type' => 'repositoryPHID',
        'value' => $repository->getPHID(),
      ),
    );
    if ($parents) {
      $xactions[] = array(
        'type' => 'parents.set',
        'value' => $parents,
      );
    }

    $result = id(new ConduitCall(
      'differential.revision.edit',
      array(
        'transactions' => $xactions,
      )))
      ->setUser($author)
      ->execute();

    return id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withPHIDs(array($result['object']['phid']))
      ->needActiveDiffs(true)
      ->executeOne();
  }

  private function newDiff(
    PhabricatorUser $author,
    ?PhabricatorRepository $repository = null) {
    $raw_diff = <<<EODIFF
diff --git a/fruit b/fruit
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/fruit
@@ -0,0 +1 @@
+apple
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);

    return DifferentialDiff::newFromRawChanges($author, $changes)
      ->setRepositoryPHID($repository ? $repository->getPHID() : null)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

}
