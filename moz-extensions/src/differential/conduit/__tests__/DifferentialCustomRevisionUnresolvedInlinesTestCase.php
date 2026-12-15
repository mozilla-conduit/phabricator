<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialCustomRevisionUnresolvedInlinesTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testUnresolvedInlines() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $commented = $this->newRevision($author);
    $quiet = $this->newRevision($author);
    $phids = array($commented->getPHID(), $quiet->getPHID());

    $this->assertEqual(array(), $this->loadUnresolved($author, $phids));

    $this->editRevision($author, $commented, array(
      $this->newInlineTransaction(array('content' => 'Note to self.')),
    ));
    $this->assertUnresolved($author, $commented, false, 'author inline');

    $this->editRevision($reviewer, $commented, array(
      $this->newInlineTransaction(array('content' => 'Typo?')),
    ));
    $this->assertUnresolved($author, $commented, true, 'reviewer inline');
    $this->assertEqual(
      array($commented->getPHID()),
      $this->loadUnresolved($author, $phids));

    $inline_phid = $this->loadInlinePHID($author, $commented, 'Typo?');
    $this->editRevision($author, $commented, array(
      $this->newInlineDoneTransaction($inline_phid, true),
    ));
    $this->assertUnresolved($author, $commented, false, 'done');

    $this->editRevision($author, $commented, array(
      $this->newInlineDoneTransaction($inline_phid, false),
    ));
    $this->assertUnresolved($author, $commented, true, 'undone');
  }

  public function testUnresolvedInlinesPendingStates() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $this->editRevision($reviewer, $revision, array(
      $this->newInlineTransaction(array('content' => 'Typo?')),
    ));
    $inline_phid = $this->loadInlinePHID($author, $revision, 'Typo?');

    // Like the "Done" checkbox in the web UI, which saves a state that is
    // published with the author's next comment.
    $this->saveFixedState($inline_phid, PhabricatorInlineComment::STATE_DRAFT);
    $this->assertUnresolved($author, $revision, true, 'draft');

    $this->saveFixedState(
      $inline_phid,
      PhabricatorInlineComment::STATE_UNDRAFT);
    $this->assertUnresolved($author, $revision, false, 'undraft');
  }

  public function testUnresolvedInlinesRemovedComment() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $phids = array($revision->getPHID());
    $this->editRevision($reviewer, $revision, array(
      $this->newInlineTransaction(array('content' => 'Typo?')),
    ));
    $this->assertEqual($phids, $this->loadUnresolved($author, $phids));

    $xaction = id(new DifferentialTransactionQuery())
      ->setViewer($reviewer)
      ->withObjectPHIDs($phids)
      ->withTransactionTypes(array(DifferentialTransaction::TYPE_INLINE))
      ->executeOne();

    // Like `PhabricatorApplicationTransactionCommentEditor` does for a
    // removal: the transaction gets a blank version of its comment.
    $version = $xaction->getCommentVersion() + 1;
    $removed = $xaction->getApplicationTransactionCommentObject()
      ->setAuthorPHID($reviewer->getPHID())
      ->setViewPolicy(PhabricatorPolicies::POLICY_PUBLIC)
      ->setEditPolicy($reviewer->getPHID())
      ->setContentSource($this->newContentSource())
      ->setContent('')
      ->setIsRemoved(true)
      ->setCommentVersion($version)
      ->setTransactionPHID($xaction->getPHID())
      ->save();
    $xaction
      ->setCommentVersion($version)
      ->setCommentPHID($removed->getPHID())
      ->save();

    $this->assertEqual(
      array(),
      $this->loadUnresolved($author, $phids),
      pht('A removed comment should not be counted.'));
  }

  public function testUnresolvedInlinesHiddenRevision() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $this->editRevision($reviewer, $revision, array(
      $this->newInlineTransaction(array('content' => 'Typo?')),
    ));
    $this->editRevision($author, $revision, array(
      array(
        'type' => 'view',
        'value' => PhabricatorPolicies::POLICY_NOONE,
      ),
    ));

    $phids = array($revision->getPHID());
    $this->assertEqual(
      $phids,
      $this->loadUnresolved($author, $phids));
    $this->assertEqual(
      array(),
      $this->loadUnresolved($reviewer, $phids),
      pht('A revision the viewer cannot see should not be returned.'));
  }

  public function testUnresolvedInlinesEmpty() {
    $viewer = $this->generateNewTestUser();

    $this->assertEqual(array(), $this->loadUnresolved($viewer, array()));
    $this->assertEqual(
      array(),
      $this->loadUnresolved(
        $viewer,
        array('PHID-DREV-xxxxxxxxxxxxxxxxxxxx')));
  }

  public function testUnresolvedInlinesInvalidRevisions() {
    $viewer = $this->generateNewTestUser();

    $too_many = array();
    $limit =
      DifferentialCustomRevisionUnresolvedInlinesConduitAPIMethod::MAX_REVISIONS;
    for ($ii = 0; $ii <= $limit; $ii++) {
      $too_many[] = sprintf('PHID-DREV-%020d', $ii);
    }

    $invalid = array(
      'more revisions than the limit' => array('revisionPHIDs' => $too_many),
      'no value' => array(),
      'null' => array('revisionPHIDs' => null),
      'a string' => array('revisionPHIDs' => 'PHID-DREV-xxxxxxxxxxxxxxxxxxxx'),
      'a map' => array(
        'revisionPHIDs' => array('phid' => 'PHID-DREV-xxxxxxxxxxxxxxxxxxxx'),
      ),
      'a list with a number' => array('revisionPHIDs' => array(1)),
    );
    foreach ($invalid as $name => $params) {
      $caught = null;
      try {
        id(new ConduitCall(
          'differential.custom.revision.unresolved-inlines',
          $params))
          ->setUser($viewer)
          ->execute();
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertEqual(
        'ERR-INVALID-PARAMETER',
        $caught ? $caught->getMessage() : null,
        pht('A request with %s should be rejected.', $name));
    }
  }

  private function assertUnresolved(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $expect,
    $label) {

    $is_done = array();
    foreach ($this->loadInlines($viewer, $revision) as $inline) {
      $is_done[] = $inline['fields']['isDone'];
    }
    $this->assertEqual($expect, in_array(false, $is_done, true), $label);

    $unresolved = $this->loadUnresolved(
      $viewer,
      array($revision->getPHID()));
    $this->assertEqual(
      $expect ? array($revision->getPHID()) : array(),
      $unresolved,
      $label);
  }

  private function loadUnresolved(PhabricatorUser $viewer, array $phids) {
    return id(new ConduitCall(
      'differential.custom.revision.unresolved-inlines',
      array(
        'revisionPHIDs' => $phids,
      )))
      ->setUser($viewer)
      ->execute();
  }

  private function saveFixedState($inline_phid, $state) {
    id(new DifferentialTransactionComment())
      ->loadOneWhere('phid = %s', $inline_phid)
      ->setFixedState($state)
      ->save();
  }

  private function loadInlinePHID(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $content) {

    foreach ($this->loadInlines($viewer, $revision) as $inline) {
      $comment = $inline['comments'][0];
      if ($comment['content']['raw'] === $content) {
        return $comment['phid'];
      }
    }

    return null;
  }

  private function newInlineTransaction(array $value) {
    return array(
      'type' => 'inline',
      'value' => $value + array(
        'path' => 'fruit',
        'line' => 1,
      ),
    );
  }

  private function newInlineDoneTransaction($inline_phid, $done) {
    return array(
      'type' => 'inline.done',
      'value' => array(
        'commentPHID' => $inline_phid,
        'done' => $done,
      ),
    );
  }

  private function newRevision(PhabricatorUser $author) {
    $raw_diff = <<<EODIFF
diff --git a/fruit b/fruit
new file mode 100644
index 0000000..1c0f49d
--- /dev/null
+++ b/fruit
@@ -0,0 +1,2 @@
+apple
+banan
EODIFF;

    $changes = id(new ArcanistDiffParser())->parseDiff($raw_diff);
    $diff = DifferentialDiff::newFromRawChanges($author, $changes)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();

    $result = id(new ConduitCall(
      'differential.revision.edit',
      array(
        'transactions' => array(
          array(
            'type' => 'update',
            'value' => $diff->getPHID(),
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

  private function loadInlines(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    $result = id(new ConduitCall(
      'transaction.search',
      array(
        'objectIdentifier' => $revision->getPHID(),
      )))
      ->setUser($viewer)
      ->execute();

    $inlines = array();
    foreach ($result['data'] as $xaction) {
      if ($xaction['type'] === 'inline') {
        $inlines[] = $xaction;
      }
    }

    return $inlines;
  }

}
