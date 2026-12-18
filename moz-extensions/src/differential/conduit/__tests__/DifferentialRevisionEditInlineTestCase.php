<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialRevisionEditInlineTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testPublishInlineComments() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $diff = $revision->loadActiveDiff();

    $this->editTestRevision($reviewer, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'path' => 'fruit',
          'line' => 2,
          'length' => 2,
          'content' => 'Is this spelled right?',
          'suggestionText' => "banana\ncherry",
        ),
      ),
    ));

    $inlines = $this->loadInlines($author, $revision);
    $this->assertEqual(1, count($inlines));

    $inline = head($inlines);
    $fields = $inline['fields'];
    $this->assertEqual($reviewer->getPHID(), $inline['authorPHID']);
    $this->assertEqual(
      'Is this spelled right?',
      $inline['comments'][0]['content']['raw']);
    $this->assertEqual((int)$diff->getID(), $fields['diff']['id']);
    $this->assertEqual('fruit', $fields['path']);
    $this->assertEqual(2, $fields['line']);
    $this->assertEqual(2, $fields['length']);
    $this->assertEqual(true, $fields['isNewFile']);
    $this->assertEqual(null, $fields['replyToCommentPHID']);
    $this->assertEqual(false, $fields['isDone']);
    $this->assertEqual(true, $fields['hasSuggestion']);
    // A missing trailing newline is added.
    $this->assertEqual("banana\ncherry\n", $fields['suggestionText']);

    // A reply goes on the same lines as its parent. The author's own inlines
    // start out as "Done".
    $parent_phid = $inline['comments'][0]['phid'];
    $this->editTestRevision($author, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'replyToCommentPHID' => $parent_phid,
          'content' => 'Fixed.',
        ),
      ),
    ));

    $inlines = $this->loadInlines($author, $revision);
    $this->assertEqual(2, count($inlines));

    // "transaction.search" returns the newest transactions first.
    $reply = head($inlines);
    $fields = $reply['fields'];
    $this->assertEqual($author->getPHID(), $reply['authorPHID']);
    $this->assertEqual('Fixed.', $reply['comments'][0]['content']['raw']);
    $this->assertEqual('fruit', $fields['path']);
    $this->assertEqual(2, $fields['line']);
    $this->assertEqual(2, $fields['length']);
    $this->assertEqual($parent_phid, $fields['replyToCommentPHID']);
    $this->assertEqual(true, $fields['isDone']);
    $this->assertEqual(false, $fields['hasSuggestion']);

    // Values from form-encoded calls arrive as strings.
    $this->editTestRevision($reviewer, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'diff' => (string)$diff->getID(),
          'path' => 'basket',
          'line' => '2',
          'isNewFile' => 'false',
          'content' => 'Old side.',
        ),
      ),
    ));

    $inlines = $this->loadInlines($author, $revision);
    $fields = head($inlines)['fields'];
    $this->assertEqual('basket', $fields['path']);
    $this->assertEqual(2, $fields['line']);
    $this->assertEqual(1, $fields['length']);
    $this->assertEqual(false, $fields['isNewFile']);
  }

  public function testSuggestionTextEndsWithNewline() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $cases = array(
      'missing newline' => array('banana', "banana\n"),
      'has newline' => array("banana\n", "banana\n"),
      'several lines' => array("banana\ncherry", "banana\ncherry\n"),
      // An empty suggestion deletes the lines, so it stays empty.
      'deletion' => array('', ''),
    );

    foreach ($cases as $label => $case) {
      list($suggestion_text, $expect) = $case;

      $this->editTestRevision($reviewer, $revision, array(
        array(
          'type' => 'inline',
          'value' => array(
            'path' => 'fruit',
            'line' => 2,
            'content' => $label,
            'suggestionText' => $suggestion_text,
          ),
        ),
      ));

      $fields = head($this->loadInlines($author, $revision))['fields'];
      $this->assertEqual(true, $fields['hasSuggestion'], $label);
      $this->assertEqual($expect, $fields['suggestionText'], $label);
    }
  }

  public function testRejectInvalidInlineComments() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $cases = array(
      'not a dictionary' => array(array('fruit'), 'must be a dictionary'),
      'unknown key' => array(
        array(
          'path' => 'fruit',
          'line' => 1,
          'content' => 'x',
          'lineNumber' => 1,
        ),
        'unknown keys: lineNumber',
      ),
      'no path' => array(
        array('line' => 1, 'content' => 'x'),
        'must have a "path"',
      ),
      'unknown path' => array(
        array('path' => 'vegetable', 'line' => 1, 'content' => 'x'),
        'is not a file changed by diff',
      ),
      'no line' => array(
        array('path' => 'fruit', 'content' => 'x'),
        'must have a "line"',
      ),
      'zero line' => array(
        array('path' => 'fruit', 'line' => 0, 'content' => 'x'),
        '"line" must be a positive integer',
      ),
      'zero length' => array(
        array('path' => 'fruit', 'line' => 1, 'length' => 0, 'content' => 'x'),
        '"length" must be a positive integer',
      ),
      'bad isNewFile' => array(
        array(
          'path' => 'fruit',
          'line' => 1,
          'isNewFile' => 'yes',
          'content' => 'x',
        ),
        '"isNewFile" must be a boolean',
      ),
      'empty comment' => array(
        array('path' => 'fruit', 'line' => 1),
        'must have a nonempty',
      ),
      'empty suggestion only' => array(
        array('path' => 'fruit', 'line' => 1, 'suggestionText' => ''),
        'must have a nonempty',
      ),
      'unknown diff' => array(
        array(
          'diff' => 'PHID-DIFF-xxxxxxxxxxxxxxxxxxxx',
          'path' => 'fruit',
          'line' => 1,
          'content' => 'x',
        ),
        'is not a diff of this revision',
      ),
      'unknown reply' => array(
        array(
          'replyToCommentPHID' => 'PHID-XCMT-xxxxxxxxxxxxxxxxxxxx',
          'content' => 'x',
        ),
        'is not a published inline comment',
      ),
    );

    foreach ($cases as $label => $case) {
      list($value, $message) = $case;

      $caught = null;
      try {
        $this->editTestRevision($author, $revision, array(
          array(
            'type' => 'inline',
            'value' => $value,
          ),
        ));
      } catch (Exception $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof Exception, $label);
      $this->assertTrue(
        strpos($caught->getMessage(), $message) !== false,
        pht('%s: %s', $label, $caught->getMessage()));
    }

    $this->assertEqual(array(), $this->loadInlines($author, $revision));
  }

  public function testInlineWithUpdateGoesOnPreviousDiff() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $old_diff = $revision->loadActiveDiff();

    $new_diff = $this->generateNewTestDiff($author, <<<EODIFF
diff --git a/fruit b/fruit
new file mode 100644
index 0000000..2b36a4f
--- /dev/null
+++ b/fruit
@@ -0,0 +1,3 @@
+apple
+banana
+cherry
EODIFF
      );

    // Without a "diff", the inline goes on the diff that was active before
    // the edit, even if the same edit updates the diff.
    $this->editTestRevision($author, $revision, array(
      array(
        'type' => 'update',
        'value' => $new_diff->getPHID(),
      ),
      array(
        'type' => 'inline',
        'value' => array(
          'path' => 'fruit',
          'line' => 2,
          'content' => 'Is this spelled right?',
        ),
      ),
    ));

    $this->assertEqual(
      (int)$new_diff->getID(),
      (int)$revision->loadActiveDiff()->getID());

    $fields = head($this->loadInlines($author, $revision))['fields'];
    $this->assertEqual((int)$old_diff->getID(), $fields['diff']['id']);
  }

  public function testRejectReplyLocation() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $this->editTestRevision($reviewer, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'path' => 'fruit',
          'line' => 2,
          'content' => 'Is this spelled right?',
        ),
      ),
    ));
    $parent = head($this->loadInlines($author, $revision));
    $parent_phid = $parent['comments'][0]['phid'];

    // A reply can not move away from the comment it replies to, even to the
    // same lines.
    $cases = array(
      'path' => array('path' => 'fruit'),
      'line' => array('line' => 1),
      'length' => array('length' => 2),
      'isNewFile' => array('isNewFile' => true),
      'diff' => array('diff' => $parent['fields']['diff']['id']),
    );

    foreach ($cases as $key => $location) {
      $caught = null;
      try {
        $this->editTestRevision($author, $revision, array(
          array(
            'type' => 'inline',
            'value' => $location + array(
              'replyToCommentPHID' => $parent_phid,
              'content' => 'Fixed.',
            ),
          ),
        ));
      } catch (Exception $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof Exception, $key);
      $this->assertTrue(
        strpos($caught->getMessage(), 'can not have these keys: '.$key)
          !== false,
        pht('%s: %s', $key, $caught->getMessage()));
    }

    $this->assertEqual(1, count($this->loadInlines($author, $revision)));
  }

  public function testMarkInlineDone() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $inline_phid = $this->newReviewerInline($reviewer, $revision);

    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($inline_phid, true),
    ));
    $fields = head($this->loadInlines($author, $revision))['fields'];
    $this->assertEqual(true, $fields['isDone']);

    // Form-encoded Conduit calls send booleans as strings.
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($inline_phid, 'false'),
    ));
    $fields = head($this->loadInlines($author, $revision))['fields'];
    $this->assertEqual(false, $fields['isDone']);

    // Unlike the web UI, users other than the revision author, like bots
    // acting on comments, can mark inline comments as done.
    $bot = $this->generateNewTestUser();
    $this->editTestRevision($bot, $revision, array(
      $this->newInlineDoneTransaction($inline_phid, true),
    ));
    $fields = head($this->loadInlines($author, $revision))['fields'];
    $this->assertEqual(true, $fields['isDone']);
  }

  public function testInlineDoneMergesWithPendingDoneStates() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $first_phid = $this->newReviewerInline($reviewer, $revision);
    $second_phid = $this->newReviewerInline($reviewer, $revision);
    $third_phid = $this->newReviewerInline($reviewer, $revision);
    $fourth_phid = $this->newReviewerInline($reviewer, $revision);

    // Like ticking the "Done" checkbox in the web UI, which saves a pending
    // state that is published with the author's next comment.
    foreach (array($first_phid, $fourth_phid) as $pending_phid) {
      id(new DifferentialTransactionComment())
        ->loadOneWhere('phid = %s', $pending_phid)
        ->setFixedState(PhabricatorInlineComment::STATE_DRAFT)
        ->save();
    }

    // The explicit state wins over the pending one.
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($second_phid, true),
      $this->newInlineDoneTransaction($third_phid, true),
      $this->newInlineDoneTransaction($fourth_phid, false),
      array(
        'type' => 'comment',
        'value' => 'Fixed these.',
      ),
    ));

    $done = array();
    foreach ($this->loadInlines($author, $revision) as $inline) {
      $phid = $inline['comments'][0]['phid'];
      $done[$phid] = $inline['fields']['isDone'];
    }
    $this->assertEqual(
      array(
        $first_phid => true,
        $second_phid => true,
        $third_phid => true,
        $fourth_phid => false,
      ),
      array_select_keys(
        $done,
        array($first_phid, $second_phid, $third_phid, $fourth_phid)));

    $first = id(new DifferentialTransactionComment())->loadOneWhere(
      'phid = %s',
      $first_phid);
    $this->assertEqual(
      PhabricatorInlineComment::STATE_DONE,
      $first->getFixedState());

    $state_xactions = id(new DifferentialTransactionQuery())
      ->setViewer($author)
      ->withObjectPHIDs(array($revision->getPHID()))
      ->withTransactionTypes(array(PhabricatorTransactions::TYPE_INLINESTATE))
      ->execute();
    $this->assertEqual(1, count($state_xactions));
    $this->assertEqual(
      array(
        $first_phid => PhabricatorInlineComment::STATE_DONE,
        $second_phid => PhabricatorInlineComment::STATE_DONE,
        $third_phid => PhabricatorInlineComment::STATE_DONE,
        $fourth_phid => PhabricatorInlineComment::STATE_UNDONE,
      ),
      array_select_keys(
        head($state_xactions)->getNewValue(),
        array($first_phid, $second_phid, $third_phid, $fourth_phid)));
  }

  public function testInlineDoneOnlyEditPublishesPendingDoneStates() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $pending_phid = $this->newReviewerInline($reviewer, $revision);
    $explicit_phid = $this->newReviewerInline($reviewer, $revision);

    $this->loadInlineStorage($pending_phid)
      ->setFixedState(PhabricatorInlineComment::STATE_DRAFT)
      ->save();

    // Without a comment, the pending state is still published.
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($explicit_phid, true),
    ));

    $this->assertEqual(
      PhabricatorInlineComment::STATE_DONE,
      $this->loadInlineStorage($pending_phid)->getFixedState());

    $state_xactions = $this->loadInlineStateTransactions($revision);
    $this->assertEqual(1, count($state_xactions));
    $this->assertEqual(
      array(
        $pending_phid => PhabricatorInlineComment::STATE_DONE,
        $explicit_phid => PhabricatorInlineComment::STATE_DONE,
      ),
      array_select_keys(
        head($state_xactions)->getNewValue(),
        array($pending_phid, $explicit_phid)));
  }

  public function testInlineDoneWithFirstReply() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $parent_phid = $this->newReviewerInline($reviewer, $revision);
    $this->assertEqual(
      0,
      (int)$this->loadInlineStorage($parent_phid)->getHasReplies());

    // See T16847. The first reply to an inline must not undo marking it as
    // done in the same edit.
    $this->editTestRevision($author, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'replyToCommentPHID' => $parent_phid,
          'content' => 'Fixed.',
        ),
      ),
      $this->newInlineDoneTransaction($parent_phid, true),
    ));

    $parent = $this->loadInlineStorage($parent_phid);
    $this->assertEqual(
      PhabricatorInlineComment::STATE_DONE,
      $parent->getFixedState());
    $this->assertEqual(1, (int)$parent->getHasReplies());
  }

  public function testInlineDoneSkipsUnchangedInlines() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $first_phid = $this->newReviewerInline($reviewer, $revision);
    $second_phid = $this->newReviewerInline($reviewer, $revision);
    $third_phid = $this->newReviewerInline($reviewer, $revision);

    // An inline which has never been marked is already "Not Done".
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($first_phid, false),
    ));
    $this->assertEqual(array(), $this->loadInlineStateTransactions($revision));

    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($first_phid, true),
      $this->newInlineDoneTransaction($second_phid, true),
    ));
    $this->assertEqual(1, count($this->loadInlineStateTransactions($revision)));

    // Merged in either order, inlines which are already "Done" are no change.
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($second_phid, true),
      $this->newInlineDoneTransaction($first_phid, true),
    ));
    $this->assertEqual(1, count($this->loadInlineStateTransactions($revision)));

    // Only the inlines which change are recorded, and rendered.
    $this->editTestRevision($author, $revision, array(
      $this->newInlineDoneTransaction($first_phid, true),
      $this->newInlineDoneTransaction($third_phid, true),
    ));
    $state_xactions = $this->loadInlineStateTransactions($revision);
    $this->assertEqual(2, count($state_xactions));
    $this->assertEqual(
      array($third_phid => PhabricatorInlineComment::STATE_DONE),
      head($state_xactions)->getNewValue());
  }

  public function testInlineDoneRereadsStateUnderLock() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $inline_phid = $this->newReviewerInline($reviewer, $revision);

    // Like a request which read the comment as "Not Done" before another
    // request marked it as "Done" and committed.
    $this->loadInlineStorage($inline_phid)
      ->setFixedState(PhabricatorInlineComment::STATE_DONE)
      ->save();

    $xaction = id(new DifferentialTransaction())
      ->setTransactionType(PhabricatorTransactions::TYPE_INLINESTATE)
      ->setIgnoreOnNoEffect(true)
      ->setMetadataValue('inline.explicit', true)
      ->setOldValue(
        array($inline_phid => PhabricatorInlineComment::STATE_UNDONE))
      ->setNewValue(
        array($inline_phid => PhabricatorInlineComment::STATE_UNDONE));

    id(new DifferentialTransactionEditor())
      ->setActor($author)
      ->setContentSource($this->newContentSource())
      ->setContinueOnNoEffect(true)
      ->applyTransactions($revision, array($xaction));

    $this->assertEqual(
      PhabricatorInlineComment::STATE_UNDONE,
      $this->loadInlineStorage($inline_phid)->getFixedState());
  }

  public function testRejectInvalidInlineDone() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $inline_phid = $this->newReviewerInline($reviewer, $revision);

    $cases = array(
      'not a dictionary' => array(
        $author,
        array($inline_phid),
        'must be a dictionary',
      ),
      'unknown key' => array(
        $author,
        array('commentPHID' => $inline_phid, 'done' => true, 'x' => 1),
        'unknown keys: x',
      ),
      'no comment' => array(
        $author,
        array('done' => true),
        'must have a "commentPHID"',
      ),
      'no done' => array(
        $author,
        array('commentPHID' => $inline_phid),
        'must have a boolean "done"',
      ),
      'non-boolean done' => array(
        $author,
        array('commentPHID' => $inline_phid, 'done' => 'yes'),
        'Expected boolean',
      ),
      'unknown comment' => array(
        $author,
        array(
          'commentPHID' => 'PHID-XCMT-xxxxxxxxxxxxxxxxxxxx',
          'done' => true,
        ),
        'is not a published inline comment',
      ),
    );

    foreach ($cases as $label => $case) {
      list($actor, $value, $message) = $case;

      $caught = null;
      try {
        $this->editTestRevision($actor, $revision, array(
          array(
            'type' => 'inline.done',
            'value' => $value,
          ),
        ));
      } catch (Exception $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof Exception, $label);
      $this->assertTrue(
        strpos($caught->getMessage(), $message) !== false,
        pht('%s: %s', $label, $caught->getMessage()));
    }

    $fields = head($this->loadInlines($author, $revision))['fields'];
    $this->assertEqual(false, $fields['isDone']);
  }

  public function testCreateInlineChecksRevisionAccess() {
    $author = $this->generateNewTestUser();
    $stranger = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $revision->setViewPolicy($author->getPHID())->save();
    $diff = $revision->loadActiveDiff();
    $orphan = $this->generateNewTestDiff($author);

    // Each case is a caller, the revision or diff they name, and the error
    // they get. A hidden revision named by ID raises the usual policy error.
    $cases = array(
      array(
        $stranger,
        array('diffID' => $diff->getID()),
        'ERR-BAD-DIFF',
      ),
      array(
        $stranger,
        array('revisionID' => $revision->getID()),
        'PhabricatorPolicyException',
      ),
      array(
        $author,
        array('diffID' => $orphan->getID()),
        'ERR-BAD-DIFF',
      ),
    );
    foreach ($cases as $case) {
      list($viewer, $target, $error) = $case;
      $caught = null;
      try {
        $this->createInline($viewer, $target);
      } catch (Exception $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof Exception, $error);
      if ($caught instanceof ConduitException) {
        $this->assertEqual($error, $caught->getMessage());
      } else {
        $this->assertEqual($error, get_class($caught));
      }
    }
    $this->assertEqual(array(), $this->loadDrafts($revision));

    // Someone who can see the revision can still comment by diff ID.
    $result = $this->createInline($author, array(
      'diffID' => $diff->getID(),
    ));
    $drafts = $this->loadDrafts($revision);
    $this->assertEqual(1, count($drafts));
    $this->assertEqual((int)$result['id'], (int)head($drafts)->getID());
    $this->assertEqual((int)$diff->getID(), (int)$result['diffID']);
  }

  public function testDraftInlinesArePrivateUntilSubmitted() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $other = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $target = array('revisionID' => $revision->getID());

    $draft = $this->createInline($reviewer, $target);
    $other_draft = $this->createInline($other, $target);

    // New drafts are still stored with a "public" view policy, like drafts
    // saved before this change, so the checks below cover those older drafts
    // too.
    $storage = id(new DifferentialTransactionComment())->load($draft['id']);
    $this->assertEqual(
      PhabricatorPolicies::POLICY_PUBLIC,
      $storage->getViewPolicy());

    // Only the reviewer can load their draft, even by ID.
    foreach (array($author, $other, $reviewer) as $viewer) {
      $found = $this->loadInlinesByID($viewer, array($draft['id']));
      $this->assertEqual(($viewer === $reviewer) ? 1 : 0, count($found));
    }

    // The revision page shows the reviewer their draft.
    $page_inlines = id(new DifferentialDiffInlineCommentQuery())
      ->setViewer($reviewer)
      ->withRevisionPHIDs(array($revision->getPHID()))
      ->withPublishableComments(true)
      ->withPublishedComments(true)
      ->execute();
    $this->assertEqual(
      array((int)$draft['id']),
      array_values(array_map('intval', mpull($page_inlines, 'getID'))));

    id(new ConduitCall('differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => 'Reviewed.',
      'action' => 'comment',
      'attach_inlines' => true,
    )))
      ->setUser($reviewer)
      ->execute();

    // Submitting shares the reviewer's draft with everyone.
    foreach (array($author, $other, $reviewer) as $viewer) {
      $found = $this->loadInlinesByID($viewer, array($draft['id']));
      $this->assertEqual(1, count($found));
    }
    $this->assertEqual(1, count($this->loadInlines($author, $revision)));

    // The other reviewer's draft stays private.
    foreach (array($author, $reviewer, $other) as $viewer) {
      $found = $this->loadInlinesByID($viewer, array($other_draft['id']));
      $this->assertEqual(($viewer === $other) ? 1 : 0, count($found));
    }
  }

  public function testCreateInlineSavesSuggestionDrafts() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $target = array(
      'revisionID' => $revision->getID(),
      'lineLength' => 1,
    );

    // Each case is a suggestion to send, the comment, and the suggestion
    // stored. A missing trailing newline is added.
    $cases = array(
      'replace' => array(
        "ban\xC3\xA4na \xF0\x9F\x8D\x8C\ncherry",
        'Is this spelled right?',
        "ban\xC3\xA4na \xF0\x9F\x8D\x8C\ncherry\n",
      ),
      'delete' => array('', 'Remove both lines.', ''),
      'text only' => array(null, 'Just a note.', null),
    );

    $expect = array();
    foreach ($cases as $label => $case) {
      list($suggestion, $content, $stored) = $case;
      $params = $target + array('content' => $content);
      if ($suggestion !== null) {
        $params['suggestionText'] = $suggestion;
      }

      $result = $this->createInline($reviewer, $params);
      $this->assertEqual(true, $result['isDraft'], $label);
      $this->assertEqual($stored, $result['suggestionText'], $label);
      $expect[$content] = $stored;

      // Reopen the draft the way the browser's inline editor does. It can
      // offer "Suggest Edit", shows the stored suggestion, and sees no
      // unsaved changes.
      $inline = id(new DifferentialDiffInlineCommentQuery())
        ->setViewer($reviewer)
        ->withIDs(array($result['id']))
        ->needInlineContext(true)
        ->executeOne()
        ->newInlineCommentObject();
      $this->assertTrue((bool)$inline->getInlineContext(), $label);
      $active = $this->normalizeContentState($inline->getContentState());
      $committed = $this->normalizeContentState(
        $inline->getCommittedContentState());
      $this->assertEqual($active, $committed, $label);
      $this->assertEqual($stored !== null, $active['hasSuggestion'], $label);
      $this->assertEqual((string)$stored, $active['suggestionText'], $label);
    }

    // Like a draft saved in the browser, the revision shows that the
    // reviewer has a draft.
    foreach (array($author, $reviewer) as $viewer) {
      $loaded = id(new DifferentialRevisionQuery())
        ->setViewer($viewer)
        ->withIDs(array($revision->getID()))
        ->needDrafts(true)
        ->executeOne();
      $this->assertEqual(
        ($viewer === $reviewer),
        $loaded->getHasDraft($viewer));
    }

    id(new ConduitCall('differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => 'Reviewed.',
      'action' => 'comment',
      'attach_inlines' => true,
    )))
      ->setUser($reviewer)
      ->execute();

    // Submitting publishes the drafts together, as saved.
    $published = array();
    foreach ($this->loadInlines($author, $revision) as $inline) {
      $fields = $inline['fields'];
      $this->assertEqual($reviewer->getPHID(), $inline['authorPHID']);
      $this->assertEqual(2, $fields['length']);
      $this->assertEqual(
        $fields['suggestionText'] !== null,
        $fields['hasSuggestion']);
      $content = $inline['comments'][0]['content']['raw'];
      $published[$content] = $fields['suggestionText'];
    }
    ksort($expect);
    ksort($published);
    $this->assertEqual($expect, $published);
  }

  public function testCreateInlineRejectsInvalidContent() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $cases = array(
      'empty' => array('content' => ''),
      'not a string' => array('content' => array('Comment.')),
      'suggestion not a string' => array(
        'content' => 'Comment.',
        'suggestionText' => array('banana'),
      ),
      'empty suggestion and content' => array(
        'content' => '',
        'suggestionText' => '',
      ),
    );
    foreach ($cases as $label => $params) {
      $caught = null;
      try {
        $this->createInline($reviewer, $params + array(
          'revisionID' => $revision->getID(),
        ));
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof ConduitException, $label);
      $this->assertEqual('ERR-BAD-CONTENT', $caught->getMessage(), $label);
    }

    $this->assertEqual(array(), $this->loadDrafts($revision));
  }

  public function testCreateInlineMarksTheAuthorsInlinesDone() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    foreach (array($author, $reviewer) as $viewer) {
      $this->createInline($viewer, array(
        'revisionID' => $revision->getID(),
      ));
      id(new ConduitCall('differential.createcomment', array(
        'revision_id' => $revision->getID(),
        'message' => 'Reviewed.',
        'attach_inlines' => true,
      )))
        ->setUser($viewer)
        ->execute();
    }

    // As in the web UI, the author's own inline is done once published.
    $done = array();
    foreach ($this->loadInlines($author, $revision) as $inline) {
      $done[$inline['authorPHID']] = $inline['fields']['isDone'];
    }
    $this->assertEqual(true, $done[$author->getPHID()]);
    $this->assertEqual(false, $done[$reviewer->getPHID()]);
  }

  private function normalizeContentState(
    PhabricatorInlineCommentContentState $state) {

    return id(new PhabricatorDiffInlineCommentContentState())
      ->readStorageMap($state->newStorageMap())
      ->newStorageMap();
  }

  private function loadInlinesByID(PhabricatorUser $viewer, array $ids) {
    return id(new DifferentialDiffInlineCommentQuery())
      ->setViewer($viewer)
      ->withIDs($ids)
      ->execute();
  }

  /**
   * Save an inline draft with "differential.createinline".
   */
  private function createInline(PhabricatorUser $viewer, array $params) {
    $params += array(
      'filePath' => 'fruit',
      'isNewFile' => true,
      'lineNumber' => 2,
      'content' => 'Is this spelled right?',
    );

    return id(new ConduitCall('differential.createinline', $params))
      ->setUser($viewer)
      ->execute();
  }

  /**
   * Load every unsubmitted inline on a revision, regardless of who wrote it.
   */
  private function loadDrafts(DifferentialRevision $revision) {
    return id(new DifferentialDiffInlineCommentQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withRevisionPHIDs(array($revision->getPHID()))
      ->withHasTransaction(false)
      ->execute();
  }

  /**
   * Publish an inline comment as a reviewer and return its PHID.
   */
  private function newReviewerInline(
    PhabricatorUser $reviewer,
    DifferentialRevision $revision) {

    $this->editTestRevision($reviewer, $revision, array(
      array(
        'type' => 'inline',
        'value' => array(
          'path' => 'fruit',
          'line' => 2,
          'content' => 'Is this spelled right?',
        ),
      ),
    ));

    $inline = head($this->loadInlines($reviewer, $revision));
    return $inline['comments'][0]['phid'];
  }

  private function loadInlineStateTransactions(
    DifferentialRevision $revision) {

    return id(new DifferentialTransactionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withObjectPHIDs(array($revision->getPHID()))
      ->withTransactionTypes(array(PhabricatorTransactions::TYPE_INLINESTATE))
      ->execute();
  }

  private function loadInlineStorage($inline_phid) {
    return id(new DifferentialTransactionComment())->loadOneWhere(
      'phid = %s',
      $inline_phid);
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
@@ -0,0 +1,3 @@
+apple
+banan
+cherry
diff --git a/basket b/basket
index 1111111..2222222 100644
--- a/basket
+++ b/basket
@@ -1,3 +1,3 @@
 apple
-pear
+plum
 fig
EODIFF;

    return $this->generateNewTestRevision(
      $author,
      $this->generateNewTestDiff($author, $raw_diff));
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
