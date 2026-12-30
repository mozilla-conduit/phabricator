<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class MozillaDiffSummarySearchEngineAttachmentTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testDiffSummary() {
    $author = $this->generateNewTestUser();
    $other = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $alone = $this->newRevision($author);

    $this->updateRevision($author, $revision);
    $expect = array(
      $revision->getPHID() => array(
        'authorPHIDs' => array($author->getPHID()),
        'repositoryPHIDs' => array(null),
      ),
      $alone->getPHID() => array(
        'authorPHIDs' => array($author->getPHID()),
        'repositoryPHIDs' => array(null),
      ),
    );
    ksort($expect);
    $this->assertEqual(
      $expect,
      $this->loadDiffSummaries($author, array($revision, $alone)));

    $this->updateRevision($other, $revision);
    $summary = idx(
      $this->loadDiffSummaries($author, array($revision)),
      $revision->getPHID());
    $authors = $summary['authorPHIDs'];
    sort($authors);
    $expect = array($author->getPHID(), $other->getPHID());
    sort($expect);
    $this->assertEqual($expect, $authors);
    $this->assertEqual(
      array(null),
      $summary['repositoryPHIDs'],
      pht('Diffs by two authors for one repository should give it once.'));
  }

  public function testDiffSummaryRepositories() {
    $author = $this->generateNewTestUser();
    $first = $this->newRepository();
    $second = $this->newRepository();
    $revision = $this->newRevision($author, $first);
    $this->updateRevision($author, $revision, $second);

    $summary = idx(
      $this->loadDiffSummaries($author, array($revision)),
      $revision->getPHID());
    $repositories = $summary['repositoryPHIDs'];
    sort($repositories);
    $expect = array($first->getPHID(), $second->getPHID());
    sort($expect);
    $this->assertEqual($expect, $repositories);
    $this->assertEqual(
      array($author->getPHID()),
      $summary['authorPHIDs'],
      pht('Diffs by one author for two repositories should give them once.'));
  }

  private function newRepository() {
    return PhabricatorRepository::initializeNewRepository(
      PhabricatorUser::getOmnipotentUser())
      ->setName(pht('Diff Summary %s', $this->getNextObjectSeed()))
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->save();
  }

  private function loadDiffSummaries(
    PhabricatorUser $viewer,
    array $revisions) {

    $result = id(new ConduitCall(
      'differential.revision.search',
      array(
        'constraints' => array(
          'phids' => mpull($revisions, 'getPHID'),
        ),
        'attachments' => array(
          'diff-summary' => true,
        ),
      )))
      ->setUser($viewer)
      ->execute();

    $summaries = ipull(
      ipull($result['data'], 'attachments', 'phid'),
      'diff-summary');
    ksort($summaries);
    return $summaries;
  }

  private function updateRevision(
    PhabricatorUser $actor,
    DifferentialRevision $revision,
    ?PhabricatorRepository $repository = null) {

    id(new ConduitCall(
      'differential.revision.edit',
      array(
        'objectIdentifier' => $revision->getPHID(),
        'transactions' => array(
          array(
            'type' => 'update',
            'value' => $this->newDiff($actor, $repository)->getPHID(),
          ),
        ),
      )))
      ->setUser($actor)
      ->execute();
  }

  private function newRevision(
    PhabricatorUser $author,
    ?PhabricatorRepository $repository = null) {
    $result = id(new ConduitCall(
      'differential.revision.edit',
      array(
        'transactions' => array(
          array(
            'type' => 'update',
            'value' => $this->newDiff($author, $repository)->getPHID(),
          ),
          array(
            'type' => 'title',
            'value' => pht('Fruit'),
          ),
          array(
            'type' => 'testPlan',
            'value' => pht('Ate it.'),
          ),
        ),
      )))
      ->setUser($author)
      ->execute();

    return id(new DifferentialRevisionQuery())
      ->setViewer($author)
      ->withPHIDs(array($result['object']['phid']))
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
      ->setAuthorPHID($author->getPHID())
      ->setRepositoryPHID($repository ? $repository->getPHID() : null)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

}
