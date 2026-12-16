<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialCustomGetRawDiffsTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testGetRawDiffs() {
    $author = $this->generateNewTestUser();

    $count = DifferentialCustomGetRawDiffsConduitAPIMethod::DIFFS_PER_QUERY + 2;
    $diff_ids = array();
    for ($ii = 0; $ii < $count; $ii++) {
      $diff_ids[] = (int)$this->newDiff($author, "fruit{$ii}")->getID();
    }
    $request_ids = array_reverse($diff_ids);
    $request_ids[] = $diff_ids[0];

    $expect = array();
    foreach (array_reverse($diff_ids) as $diff_id) {
      $expect[$diff_id] = id(new ConduitCall(
        'differential.getrawdiff',
        array(
          'diffID' => $diff_id,
        )))
        ->setUser($author)
        ->execute();
    }

    $this->assertEqual($expect, $this->loadRawDiffs($author, $request_ids));
    $this->assertEqual(array(), $this->loadRawDiffs($author, array()));
  }

  public function testGetRawDiffsErrors() {
    $author = $this->generateNewTestUser();
    $diff_id = (int)$this->newDiff($author, 'fruit')->getID();

    $too_many = range(1,
      DifferentialCustomGetRawDiffsConduitAPIMethod::MAX_DIFFS + 1);

    $hidden_id = (int)$this->newDiff($this->generateNewTestUser(), 'hidden')
      ->setViewPolicy(PhabricatorPolicies::POLICY_NOONE)
      ->save()
      ->getID();

    $cases = array(
      'missing diff' => array(
        array($diff_id, $diff_id + 1000),
        'ERR_NOT_FOUND',
      ),
      'hidden diff' => array(
        array($diff_id, $hidden_id),
        'ERR_NOT_FOUND',
      ),
      'too many diffs' => array($too_many, 'ERR-INVALID-PARAMETER'),
    );

    foreach ($cases as $label => $case) {
      list($diff_ids, $expect) = $case;

      $caught = null;
      try {
        $this->loadRawDiffs($author, $diff_ids);
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof ConduitException, $label);
      $this->assertEqual($expect, $caught->getMessage(), $label);
    }
  }

  private function loadRawDiffs(PhabricatorUser $viewer, array $diff_ids) {
    return id(new ConduitCall(
      'differential.custom.getrawdiffs',
      array(
        'diffIDs' => $diff_ids,
      )))
      ->setUser($viewer)
      ->execute();
  }

  private function newDiff(PhabricatorUser $author, $path) {
    $raw_diff = <<<EODIFF
diff --git a/{$path} b/{$path}
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/{$path}
@@ -0,0 +1,2 @@
+apple
+{$path}
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);

    return DifferentialDiff::newFromRawChanges($author, $changes)
      ->setAuthorPHID($author->getPHID())
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

}
