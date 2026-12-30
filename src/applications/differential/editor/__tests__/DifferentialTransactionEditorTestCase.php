<?php

final class DifferentialTransactionEditorTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  private function call(PhabricatorUser $viewer, $method, array $params) {
    return id(new ConduitCall($method, $params))
      ->setUser($viewer)
      ->execute();
  }

  /**
   * Gives the revision, or a new one without a PHID, a Git diff of the one
   * file `$name`, made from the one commit `sha1($name)`.
   */
  private function attachNewDiff(PhabricatorUser $viewer, $phid, $name) {
    $change = array(
      'metadata' => array(),
      'oldPath' => null,
      'currentPath' => $name,
      'awayPaths' => array(),
      'oldProperties' => array(),
      'newProperties' => array(),
      'type' => ArcanistDiffChangeType::TYPE_ADD,
      'fileType' => ArcanistDiffChangeType::FILE_TEXT,
      'commitHash' => null,
      'hunks' => array(),
    );
    $diff = $this->call(
      $viewer,
      'differential.creatediff',
      array(
        'changes' => array($change),
        'sourcePath' => '/',
        'sourceControlSystem' => DifferentialRevisionControlSystem::GIT,
      ));

    $commit = array('commit' => sha1($name), 'tree' => sha1($name.'tree'));
    $this->call(
      $viewer,
      'differential.setdiffproperty',
      array(
        'diff_id' => $diff['diffid'],
        'name' => 'local:commits',
        'data' => json_encode(array($commit['commit'] => $commit)),
      ));

    $result = $this->call(
      $viewer,
      'differential.revision.edit',
      array(
        'objectIdentifier' => $phid,
        'transactions' => array(
          array('type' => 'update', 'value' => $diff['phid']),
          array('type' => 'title', 'value' => pht('A revision')),
          array('type' => 'testPlan', 'value' => pht('None')),
        ),
      ));

    return $result['object']['phid'];
  }

  public function testNewDiffReplacesAffectedPathsAndHashes() {
    $viewer = $this->generateNewTestUser();

    $phid = $this->attachNewDiff($viewer, null, 'first');
    $this->attachNewDiff($viewer, $phid, 'second');

    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withPHIDs(array($phid))
      ->executeOne();
    $conn = $revision->establishConnection('r');

    $path_ids =
      PhabricatorRepositoryCommitChangeParserWorker::lookupOrCreatePaths(
        array('/', '/second'));
    $path_ids = array_map('intval', array_values($path_ids));
    sort($path_ids);
    $rows = queryfx_all(
      $conn,
      'SELECT pathID FROM %R WHERE revisionID = %d ORDER BY pathID',
      new DifferentialAffectedPath(),
      $revision->getID());
    $this->assertEqual(
      $path_ids,
      array_map('intval', ipull($rows, 'pathID')),
      pht('The affected paths should be those of the second diff.'));

    $rows = queryfx_all(
      $conn,
      'SELECT type, hash FROM %T WHERE revisionID = %d ORDER BY type',
      ArcanistDifferentialRevisionHash::TABLE_NAME,
      $revision->getID());
    $this->assertEqual(
      array(
        array(
          'type' => ArcanistDifferentialRevisionHash::HASH_GIT_COMMIT,
          'hash' => sha1('second'),
        ),
        array(
          'type' => ArcanistDifferentialRevisionHash::HASH_GIT_TREE,
          'hash' => sha1('secondtree'),
        ),
      ),
      $rows,
      pht('The commit hashes should be those of the second diff.'));
  }

  public function testNewRevisionDeletesNoAffectedPathsOrHashes() {
    $viewer = $this->generateNewTestUser();

    $deletes = array();
    $listening = true;
    PhutilServiceProfiler::getInstance()->addListener(
      function ($event, $id, array $data) use (&$deletes, &$listening) {
        if (!$listening || $event != 'begin') {
          return;
        }
        $query = (string)idx($data, 'query');
        $pattern =
          '/^DELETE FROM \S*differential_(affectedpath|revisionhash)\b/';
        if (preg_match($pattern, $query)) {
          $deletes[] = $query;
        }
      });

    $this->attachNewDiff($viewer, null, 'first');
    $listening = false;

    $this->assertEqual(
      array(),
      $deletes,
      pht('A new revision has no affected paths or commit hashes to delete.'));
  }

}
