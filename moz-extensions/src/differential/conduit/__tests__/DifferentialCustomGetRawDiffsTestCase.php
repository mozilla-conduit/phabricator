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

    $rename = <<<EODIFF
diff --git a/apple b/pear
similarity index 100%
rename from apple
rename to pear
EODIFF;

    $binary = <<<EODIFF
diff --git a/fruit.png b/fruit.png
new file mode 100644
index 0000000..1c0f49d
Binary files /dev/null and b/fruit.png differ
EODIFF;

    $diff_ids = array(
      (int)$this->newTextDiff($author, 'fruit0')->getID(),
      (int)$this->newTextDiff($author, 'fruit1')->getID(),
      (int)$this->newDiff($author, $rename)->getID(),
      (int)$this->newDiff($author, $binary)->getID(),
    );

    // A request that is not JSON sends the IDs as strings.
    $request_ids = array_reverse($diff_ids);
    $request_ids[] = (string)$diff_ids[0];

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
    $other = $this->generateNewTestUser();
    $diff_id = (int)$this->newTextDiff($author, 'fruit')->getID();

    $too_many = range(1,
      DifferentialCustomGetRawDiffsConduitAPIMethod::MAX_DIFFS + 1);

    $hidden_id = (int)$this->newTextDiff($other, 'hidden')
      ->setViewPolicy(PhabricatorPolicies::POLICY_NOONE)
      ->save()
      ->getID();

    $hidden_revision_diff = $this->newTextDiff($other, 'revision');
    $hidden_revision_id = (int)$hidden_revision_diff->getID();
    id(new ConduitCall(
      'differential.revision.edit',
      array(
        'transactions' => array(
          array(
            'type' => 'update',
            'value' => $hidden_revision_diff->getPHID(),
          ),
          array('type' => 'title', 'value' => pht('Fruit')),
          array('type' => 'testPlan', 'value' => pht('Ate it.')),
          array('type' => 'view', 'value' => PhabricatorPolicies::POLICY_NOONE),
        ),
      )))
      ->setUser($other)
      ->execute();

    $this->assertEqual(
      array($hidden_revision_id),
      array_keys($this->loadRawDiffs($other, array($hidden_revision_id))),
      pht('The author of a hidden revision should get its diff.'));

    $cases = array(
      'missing diff' => array(
        array('diffIDs' => array($diff_id, $diff_id + 1000)),
        'ERR_NOT_FOUND',
      ),
      'hidden diff' => array(
        array('diffIDs' => array($diff_id, $hidden_id)),
        'ERR_NOT_FOUND',
      ),
      'diff of a hidden revision' => array(
        array('diffIDs' => array($diff_id, $hidden_revision_id)),
        'ERR_NOT_FOUND',
      ),
      'too many diffs' => array(
        array('diffIDs' => $too_many),
        'ERR-INVALID-PARAMETER',
      ),
      'no value' => array(array(), 'ERR-INVALID-PARAMETER'),
      'null' => array(array('diffIDs' => null), 'ERR-INVALID-PARAMETER'),
      'a string' => array(
        array('diffIDs' => (string)$diff_id),
        'ERR-INVALID-PARAMETER',
      ),
      'a map' => array(
        array('diffIDs' => array('id' => $diff_id)),
        'ERR-INVALID-PARAMETER',
      ),
      'a list with a word' => array(
        array('diffIDs' => array($diff_id, 'fruit')),
        'ERR-INVALID-PARAMETER',
      ),
      'a list with a zero' => array(
        array('diffIDs' => array($diff_id, 0)),
        'ERR-INVALID-PARAMETER',
      ),
      'a list with a negative number' => array(
        array('diffIDs' => array($diff_id, -1)),
        'ERR-INVALID-PARAMETER',
      ),
    );

    foreach ($cases as $label => $case) {
      list($params, $expect) = $case;

      $caught = null;
      try {
        id(new ConduitCall('differential.custom.getrawdiffs', $params))
          ->setUser($author)
          ->execute();
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertEqual(
        $expect,
        $caught ? $caught->getMessage() : null,
        $label);
    }
  }

  public function testGetRawDiffsByteLimit() {
    $author = $this->generateNewTestUser();
    $diff_ids = array(
      (int)$this->newTextDiff($author, 'fruit0')->getID(),
      (int)$this->newTextDiff($author, 'fruit1')->getID(),
    );

    $patches = DifferentialCustomGetRawDiffsConduitAPIMethod::loadRawDiffs(
      $author,
      $diff_ids,
      null);
    $first_bytes = strlen($patches[$diff_ids[0]]);
    $total_bytes = $first_bytes + strlen($patches[$diff_ids[1]]);

    $this->assertEqual(
      $patches,
      DifferentialCustomGetRawDiffsConduitAPIMethod::loadRawDiffs(
        $author,
        $diff_ids,
        2 * $total_bytes),
      pht('Raw diffs within the limit should be returned.'));

    $limits = array(
      'the first diff does not fit' => 1,
      'the first diff leaves no bytes' => $first_bytes,
      'the second diff does not fit' => $first_bytes + 1,
    );
    foreach ($limits as $label => $limit) {
      $caught = null;
      try {
        DifferentialCustomGetRawDiffsConduitAPIMethod::loadRawDiffs(
          $author,
          $diff_ids,
          $limit);
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertEqual(
        'ERR-TOO-LARGE',
        $caught ? $caught->getMessage() : null,
        $label);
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

  private function newTextDiff(PhabricatorUser $author, $path) {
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

    return $this->newDiff($author, $raw_diff);
  }

  private function newDiff(PhabricatorUser $author, $raw_diff) {
    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);

    return DifferentialDiff::newFromRawChanges($author, $changes)
      ->setAuthorPHID($author->getPHID())
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();
  }

}
