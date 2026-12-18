<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialEditDraftsTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testDraftsArePrivateToTheirAuthor() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $other = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $diff = $revision->loadActiveDiff();

    $result = $this->editDrafts($reviewer, $revision, array(
      'comment' => "Please fold the Record case into EncodesRealtime.\n",
      'inlines' => array(
        array(
          'path' => 'fruit',
          'line' => 2,
          'length' => 2,
          'content' => 'Is this spelled right?',
          'suggestionText' => "banana\ncherry",
        ),
        $this->newInline(1, 'Nice.'),
      ),
    ));
    $this->editDrafts($other, $revision, array(
      'comment' => 'Mine.',
      'inlines' => array($this->newInline(1, 'Mine.')),
    ));

    $this->assertEqual((int)$revision->getID(), $result['revisionID']);
    $this->assertEqual(
      "Please fold the Record case into EncodesRealtime.\n",
      $result['comment']);
    $this->assertEqual('', $result['previousComment']);

    // Inlines come in the order they are submitted, in the shape
    // "transaction.search" reports them.
    list($first, $second) = $result['inlines'];
    $this->assertTrue($first['id'] < $second['id']);
    $this->assertEqual(
      array(
        'id' => $first['id'],
        'phid' => $first['phid'],
        'diff' => array(
          'id' => (int)$diff->getID(),
          'phid' => $diff->getPHID(),
        ),
        'path' => 'fruit',
        'line' => 2,
        'length' => 2,
        'isNewFile' => true,
        'replyToCommentPHID' => null,
        'content' => 'Is this spelled right?',
        'suggestionText' => "banana\ncherry\n",
        'label' => null,
      ),
      $first);
    $this->assertEqual('Nice.', $second['content']);
    $this->assertEqual(1, $second['length']);
    $this->assertEqual(null, $second['suggestionText']);

    // Reading changes nothing, and shows the same review.
    $expect = $result;
    $expect['previousComment'] = $result['comment'];
    $this->assertEqual($expect, $this->readDrafts($reviewer, $revision));
    $this->assertEqual(
      $result['comment'],
      $this->loadDraft($reviewer, $revision)->getProperty('comment'));
    $this->assertTrue($this->hasDraft($reviewer, $revision));

    // Nobody else sees them, or sees the revision among their drafts.
    $this->assertEqual(
      array(
        'revisionID' => (int)$revision->getID(),
        'comment' => '',
        'commentLabel' => null,
        'previousComment' => '',
        'actions' => array(),
        'inlines' => array(),
      ),
      $this->readDrafts($author, $revision));
    $this->assertEqual(null, $this->loadDraft($author, $revision));
    $this->assertFalse($this->hasDraft($author, $revision));
  }

  public function testCommentModes() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    // Each case is a comment, its mode, and the text of the comment box
    // afterward.
    $cases = array(
      array('Looks close.', null, 'Looks close.'),
      // Saving the same text again, give or take surrounding whitespace,
      // changes nothing.
      array("Looks close.\n", 'create', 'Looks close.'),
      array('One more thing.', 'append', "Looks close.\n\nOne more thing."),
      array(' ', 'append', "Looks close.\n\nOne more thing."),
      array('Three.', 'replace', 'Three.'),
      array('', 'replace', ''),
      array('Four.', 'append', 'Four.'),
    );
    $previous = '';
    foreach ($cases as $case) {
      list($comment, $mode, $expect) = $case;
      $params = array('comment' => $comment);
      if ($mode !== null) {
        $params['commentMode'] = $mode;
      }

      $result = $this->editDrafts($reviewer, $revision, $params);
      $this->assertEqual($expect, $result['comment'], $comment);
      $this->assertEqual($previous, $result['previousComment'], $comment);
      $this->assertEqual(
        $expect,
        $this->loadDraft($reviewer, $revision)->getProperty('comment'));
      // An empty comment box leaves nothing to submit.
      $this->assertEqual(
        (bool)strlen($expect),
        $this->hasDraft($reviewer, $revision));
      $previous = $expect;
    }

    // By default, other text in the comment box is never discarded.
    $this->assertConduitError(
      'ERR-DRAFT-EXISTS',
      $reviewer,
      $revision,
      array('comment' => 'Something else.'));
    $this->assertEqual(
      'Four.',
      $this->readDrafts($reviewer, $revision)['comment']);

    // An empty comment saves no draft.
    $other = $this->generateNewTestUser();
    foreach (array('create', 'append', 'replace') as $mode) {
      $result = $this->editDrafts($other, $revision, array(
        'comment' => '',
        'commentMode' => $mode,
      ));
      $this->assertEqual('', $result['comment']);
      $this->assertEqual(null, $this->loadDraft($other, $revision));
    }
  }

  public function testKeepTheRestOfTheCommentDraft() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    // A draft as the web UI saves it, with "Request Changes" selected and
    // remarkup metadata.
    $actions = array(
      array(
        'type' => 'reject',
        'value' => true,
      ),
    );
    $metadata = array(
      'attachedFilePHIDs' => array(),
    );
    PhabricatorVersionedDraft::loadOrCreateDraft(
      $revision->getPHID(),
      $reviewer->getPHID(),
      0)
      ->setProperty('comment', 'Typed in the browser.')
      ->setProperty('metadata', $metadata)
      ->setProperty('actions', $actions)
      ->save();

    $result = $this->editDrafts($reviewer, $revision, array(
      'comment' => 'Written in the terminal.',
      'commentMode' => 'append',
    ));
    $this->assertEqual($actions, $result['actions']);

    $draft = $this->loadDraft($reviewer, $revision);
    $this->assertEqual(
      "Typed in the browser.\n\nWritten in the terminal.",
      $draft->getProperty('comment'));
    $this->assertEqual($actions, $draft->getProperty('actions'));
    $this->assertEqual($metadata, $draft->getProperty('metadata'));

    // With the action still selected, the review still has a draft.
    $this->editDrafts($reviewer, $revision, array(
      'comment' => '',
      'commentMode' => 'replace',
    ));
    $this->assertTrue($this->hasDraft($reviewer, $revision));
  }

  public function testReplaceTheInlinesWithTheSameLabel() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    // The reviewer writes an inline in the browser, another client adds one,
    // and a review tool adds three.
    list($browser) = $this->addInlines($reviewer, $revision, array(
      'From the browser.',
    ));
    $this->editDrafts($reviewer, $revision, array(
      'label' => 'other-tool',
      'inlines' => array($this->newInline(1, 'From another client.')),
    ));
    $result = $this->editDrafts($reviewer, $revision, array(
      'label' => 'review-tool',
      'inlines' => array(
        $this->newInline(1, '') + array('suggestionText' => "apples\n"),
        $this->newInline(2, '') + array('suggestionText' => "banana\n"),
        $this->newInline(3, 'Saved.'),
      ),
    ));
    $this->assertEqual(
      array(null, 'other-tool', 'review-tool', 'review-tool', 'review-tool'),
      ipull($result['inlines'], 'label'));
    list(, $other, $renamed, $reopened, $replaced) = ipull(
      $result['inlines'],
      'id');

    // The reviewer changes the suggestion of one in the browser, and changes
    // the text of another in an editor left open. Neither has the label any
    // more.
    $this->setInlineText($renamed, '', "Apples\n");
    $storage = $this->loadInline($reopened);
    $storage->newInlineCommentObject()->setIsEditing(true)->save();
    PhabricatorVersionedDraft::loadOrCreateDraft(
      $storage->getPHID(),
      $reviewer->getPHID(),
      0)
      ->setProperty(
        'inline.state',
        array(
          'text' => 'Typed, not saved.',
          'hasSuggestion' => true,
          'suggestionText' => "banana\n",
        ))
      ->save();

    $inlines = $this->readDrafts($reviewer, $revision)['inlines'];
    $this->assertEqual(
      array(null, 'other-tool', null, null, 'review-tool'),
      ipull($inlines, 'label'));

    // Saving the tool's review again replaces only the inline it saved which
    // is unchanged.
    $result = $this->editDrafts($reviewer, $revision, array(
      'label' => 'review-tool',
      'inlineMode' => 'replace',
      'inlines' => array($this->newInline(3, 'Saved again.')),
    ));
    $ids = ipull($result['inlines'], 'id');
    $this->assertEqual(
      array($browser, $other, $renamed, $reopened),
      array_slice($ids, 0, 4));
    $this->assertEqual(5, count($ids));
    $this->assertEqual('Saved again.', last($result['inlines'])['content']);
    $this->assertEqual('review-tool', last($result['inlines'])['label']);
    $this->assertEqual(1, (int)$this->loadInline($replaced)->getIsDeleted());

    // Changing an inline back to what the tool saved gives it the label back.
    $this->setInlineText($renamed, '', "apples\n");
    $inlines = $this->readDrafts($reviewer, $revision)['inlines'];
    $inlines = ipull($inlines, null, 'id');
    $this->assertEqual('review-tool', $inlines[$renamed]['label']);
  }

  public function testReplaceTheCommentWithTheSameLabel() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $result = $this->editDrafts($reviewer, $revision, array(
      'label' => 'review-tool',
      'comment' => 'First pass.',
    ));
    $this->assertEqual('review-tool', $result['commentLabel']);

    // An earlier call with the same label saved the comment, so a new one
    // replaces it without "replace". Other callers still need it.
    $result = $this->editDrafts($reviewer, $revision, array(
      'label' => 'review-tool',
      'comment' => 'Second pass.',
    ));
    $this->assertEqual('Second pass.', $result['comment']);
    $this->assertEqual('First pass.', $result['previousComment']);
    $this->assertEqual('review-tool', $result['commentLabel']);
    foreach (array(array(), array('label' => 'other-tool')) as $params) {
      $this->assertConduitError(
        'ERR-DRAFT-EXISTS',
        $reviewer,
        $revision,
        $params + array('comment' => 'Third pass.'));
    }

    // Once the reviewer types in the comment box, the label is gone, and the
    // text is no longer replaced without "replace".
    $draft = $this->loadDraft($reviewer, $revision);
    $draft->setProperty('comment', 'Second pass, and more.')->save();
    $this->assertEqual(
      null,
      $this->readDrafts($reviewer, $revision)['commentLabel']);
    $this->assertConduitError(
      'ERR-DRAFT-EXISTS',
      $reviewer,
      $revision,
      array(
        'label' => 'review-tool',
        'comment' => 'Third pass.',
      ));

    // Appending to text typed in the browser leaves the comment without a
    // label, so a later call never replaces what the reviewer typed.
    $typist = $this->generateNewTestUser();
    PhabricatorVersionedDraft::loadOrCreateDraft(
      $revision->getPHID(),
      $typist->getPHID(),
      0)
      ->setProperty('comment', 'Typed by hand.')
      ->save();
    $result = $this->editDrafts($typist, $revision, array(
      'label' => 'review-tool',
      'comment' => 'From the tool.',
      'commentMode' => 'append',
    ));
    $this->assertEqual("Typed by hand.\n\nFrom the tool.", $result['comment']);
    $this->assertEqual(null, $result['commentLabel']);
    $this->assertConduitError(
      'ERR-DRAFT-EXISTS',
      $typist,
      $revision,
      array(
        'label' => 'review-tool',
        'comment' => 'From the tool, reworded.',
      ));
    $this->assertEqual(
      "Typed by hand.\n\nFrom the tool.",
      $this->readDrafts($typist, $revision)['comment']);

    // Appending to text the same label saved keeps the label.
    $tool = $this->generateNewTestUser();
    foreach (array('One.', 'Two.') as $comment) {
      $result = $this->editDrafts($tool, $revision, array(
        'label' => 'review-tool',
        'comment' => $comment,
        'commentMode' => 'append',
      ));
    }
    $this->assertEqual("One.\n\nTwo.", $result['comment']);
    $this->assertEqual('review-tool', $result['commentLabel']);

    // Text saved without a label has none, and an empty comment box neither.
    $result = $this->editDrafts($reviewer, $revision, array(
      'comment' => 'Third pass.',
      'commentMode' => 'replace',
    ));
    $this->assertEqual(null, $result['commentLabel']);
    $result = $this->editDrafts($reviewer, $revision, array(
      'label' => 'review-tool',
      'comment' => '',
      'commentMode' => 'replace',
    ));
    $this->assertEqual(null, $result['commentLabel']);
  }

  public function testTheAuthorsInlinesStartOutDone() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    foreach (array($author, $reviewer) as $viewer) {
      $this->editDrafts($viewer, $revision, array(
        'inlines' => array($this->newInline(1, 'Note.')),
      ));
      $this->callConduit($viewer, 'differential.createcomment', array(
        'revision_id' => $revision->getID(),
        'message' => 'Notes.',
        'attach_inlines' => true,
      ));
    }

    // As in the web UI, the author's own inline is done once published.
    $done = array();
    $result = $this->callConduit($author, 'transaction.search', array(
      'objectIdentifier' => $revision->getPHID(),
    ));
    foreach ($result['data'] as $xaction) {
      if ($xaction['type'] === 'inline') {
        $done[$xaction['authorPHID']] = $xaction['fields']['isDone'];
      }
    }
    $this->assertEqual(true, $done[$author->getPHID()]);
    $this->assertEqual(false, $done[$reviewer->getPHID()]);
  }

  public function testReadTheTextOfAnOpenEditor() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $result = $this->editDrafts($reviewer, $revision, array(
      'inlines' => array(
        $this->newInline(1, 'Saved.') + array('suggestionText' => 'banana'),
      ),
    ));

    // The reviewer reopened the inline in the browser, and changed it
    // without saving it again. Submitting the review would publish this.
    $storage = $this->loadInline(head($result['inlines'])['id']);
    $storage->newInlineCommentObject()->setIsEditing(true)->save();
    $state = id(new PhabricatorDiffInlineCommentContentState())
      ->setContentText('Edited.')
      ->setContentHasSuggestion(true)
      ->setContentSuggestionText("berry\n");
    PhabricatorVersionedDraft::loadOrCreateDraft(
      $storage->getPHID(),
      $reviewer->getPHID(),
      0)
      ->setProperty('inline.state', $state->newStorageMap())
      ->save();

    $inline = head($this->readDrafts($reviewer, $revision)['inlines']);
    $this->assertEqual('Edited.', $inline['content']);
    $this->assertEqual("berry\n", $inline['suggestionText']);
  }

  public function testSubmittedAndDeletedInlinesAreNotDrafts() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $this->editDrafts($reviewer, $revision, array(
      'comment' => 'Submitted.',
      'inlines' => array($this->newInline(1, 'First.')),
    ));
    $this->callConduit($reviewer, 'differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => 'Submitted.',
      'attach_inlines' => true,
    ));
    $this->assertEqual(
      array(),
      $this->readDrafts($reviewer, $revision)['inlines']);

    $result = $this->editDrafts($reviewer, $revision, array(
      'inlines' => array($this->newInline(1, 'Second thoughts.')),
    ));
    $this->loadInline(head($result['inlines'])['id'])
      ->setIsDeleted(1)
      ->save();
    $this->assertEqual(
      array(),
      $this->readDrafts($reviewer, $revision)['inlines']);
  }

  public function testDraftAReply() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $this->editTestRevision($author, $revision, array(
      array(
        'type' => 'inline',
        'value' => $this->newInline(2, 'Typo?') + array('length' => 2),
      ),
    ));
    $parent = id(new DifferentialDiffInlineCommentQuery())
      ->setViewer($author)
      ->withRevisionPHIDs(array($revision->getPHID()))
      ->withPublishedComments(true)
      ->executeOne();

    $result = $this->editDrafts($reviewer, $revision, array(
      'inlines' => array(
        array(
          'replyToCommentPHID' => $parent->getPHID(),
          'content' => 'Yes.',
        ),
      ),
    ));

    // A reply goes on the lines of the comment it replies to.
    $reply = head($result['inlines']);
    $this->assertEqual($parent->getPHID(), $reply['replyToCommentPHID']);
    $this->assertEqual(2, $reply['line']);
    $this->assertEqual(2, $reply['length']);
    $this->assertEqual('Yes.', $reply['content']);
  }

  public function testDeleteDraftsLikeTheWebUI() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $ids = $this->addInlines($reviewer, $revision, array(
      'First.',
      'Second.',
      'Kept.',
    ));
    list($first, $second, $kept) = $ids;

    // An editor left open on the first inline holds text of its own.
    $storage = $this->loadInline($first);
    PhabricatorVersionedDraft::loadOrCreateDraft(
      $storage->getPHID(),
      $reviewer->getPHID(),
      0)
      ->setProperty('inline.state', array('text' => 'Unsaved.'))
      ->save();

    $result = $this->editDrafts($reviewer, $revision, array(
      'deleteInlineIDs' => array($first, (string)$second, $first),
    ));
    $this->assertEqual(array($kept), ipull($result['inlines'], 'id'));

    // As in the web UI, the inline is only marked as deleted, so "Undo" can
    // restore it, and the text of the open editor is gone.
    $this->assertEqual(1, (int)$this->loadInline($first)->getIsDeleted());
    $this->assertEqual(
      null,
      PhabricatorVersionedDraft::loadDraft(
        $storage->getPHID(),
        $reviewer->getPHID()));
    $this->assertTrue($this->hasDraft($reviewer, $revision));

    // Deleting them again is harmless, so a client can retry.
    $result = $this->editDrafts($reviewer, $revision, array(
      'deleteInlineIDs' => array($first, $second),
    ));
    $this->assertEqual(array($kept), ipull($result['inlines'], 'id'));

    // Without drafts left, the revision leaves the reviewer's drafts.
    $this->editDrafts($reviewer, $revision, array(
      'deleteInlineIDs' => array($kept),
    ));
    $this->assertFalse($this->hasDraft($reviewer, $revision));
  }

  public function testCheckEveryChangeBeforeMakingAny() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $other = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $elsewhere = $this->newRevision($author);

    list($submitted) = $this->addInlines($reviewer, $revision, array(
      'Submitted.',
    ));
    $this->callConduit($reviewer, 'differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => 'Submitted.',
      'attach_inlines' => true,
    ));
    list($theirs) = $this->addInlines($other, $revision, array('Theirs.'));
    list($other_revision) = $this->addInlines($reviewer, $elsewhere, array(
      'Elsewhere.',
    ));

    $this->editDrafts($reviewer, $revision, array(
      'comment' => 'Looks close.',
    ));
    list($mine) = $this->addInlines($reviewer, $revision, array('Mine.'));
    $before = $this->readDrafts($reviewer, $revision);

    // A call which changes everything, and the ways it can go wrong.
    $change = array(
      'comment' => 'Something else.',
      'commentMode' => 'replace',
      'inlines' => array($this->newInline(1, 'New.')),
      'deleteInlineIDs' => array($mine),
    );
    $not_a_file = array(
      'path' => 'vegetable',
      'line' => 1,
      'content' => 'Where?',
    );
    $cases = array(
      array('ERR-DRAFT-EXISTS', array('commentMode' => 'create')),
      array('ERR-BAD-COMMENT', array('commentMode' => 'overwrite')),
      array('ERR-BAD-COMMENT', array('comment' => array('Hello?'))),
      array('ERR-BAD-LABEL', array('label' => '')),
      array('ERR-BAD-LABEL', array('label' => array('review-tool'))),
      array('ERR-BAD-INLINE', array('inlineMode' => 'overwrite')),
      array('ERR-BAD-INLINE', array('inlineMode' => 'replace')),
      array('ERR-BAD-INLINE', array('inlines' => $this->newInline(1, 'One.'))),
      array(
        'ERR-BAD-INLINE',
        array('inlines' => array($this->newInline(1, 'New.'), $not_a_file)),
      ),
      array('ERR-BAD-INLINE', array('deleteInlineIDs' => $mine)),
      array('ERR-BAD-INLINE', array('deleteInlineIDs' => array('first'))),
    );
    $not_drafts = array(
      $submitted,
      $theirs,
      $other_revision,
      $mine + 1000,
    );
    foreach ($not_drafts as $id) {
      $cases[] = array(
        'ERR-BAD-INLINE',
        array('deleteInlineIDs' => array($mine, $id)),
      );
    }

    foreach ($cases as $case) {
      list($error, $params) = $case;
      $this->assertConduitError(
        $error,
        $reviewer,
        $revision,
        $params + $change);
      $this->assertEqual($before, $this->readDrafts($reviewer, $revision));
    }
    $this->assertEqual(
      1,
      count($this->readDrafts($other, $revision)['inlines']));
    $this->assertEqual(
      1,
      count($this->readDrafts($reviewer, $elsewhere)['inlines']));

    // Without the mistakes, every change is made.
    $result = $this->editDrafts($reviewer, $revision, $change);
    $this->assertEqual('Something else.', $result['comment']);
    $this->assertEqual(array('New.'), ipull($result['inlines'], 'content'));
  }

  public function testCheckTheRevision() {
    $author = $this->generateNewTestUser();
    $stranger = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $revision->setViewPolicy($author->getPHID())->save();

    $caught = null;
    try {
      $this->editDrafts($stranger, $revision, array(
        'comment' => 'Hello?',
      ));
    } catch (Exception $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught instanceof PhabricatorPolicyException);
    $this->assertEqual(null, $this->loadDraft($stranger, $revision));

    foreach (array(0, (int)$revision->getID() + 1000) as $id) {
      $caught = null;
      try {
        $this->callConduit($author, 'differential.editdrafts', array(
          'revisionID' => $id,
        ));
      } catch (ConduitException $ex) {
        $caught = $ex;
      }
      $this->assertTrue($caught instanceof ConduitException);
      $this->assertEqual('ERR-BAD-REVISION', $caught->getMessage());
    }
  }

  private function newInline($line, $content) {
    return array(
      'path' => 'fruit',
      'line' => $line,
      'content' => $content,
    );
  }

  /**
   * Add draft inline comments on the first line, and return their IDs.
   */
  private function addInlines(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $contents) {

    $values = array();
    foreach ($contents as $content) {
      $values[] = $this->newInline(1, $content);
    }

    $result = $this->editDrafts($viewer, $revision, array(
      'inlines' => $values,
    ));

    return array_slice(
      ipull($result['inlines'], 'id'),
      -count($contents));
  }

  private function readDrafts(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    return $this->editDrafts($viewer, $revision, array());
  }

  private function editDrafts(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $params) {

    return $this->callConduit(
      $viewer,
      'differential.editdrafts',
      $params + array(
        'revisionID' => $revision->getID(),
      ));
  }

  private function assertConduitError(
    $error,
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $params) {

    $caught = null;
    try {
      $this->editDrafts($viewer, $revision, $params);
    } catch (ConduitException $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught instanceof ConduitException, $error);
    $this->assertEqual($error, $caught->getMessage());
  }

  /**
   * Change the text of an inline the way the web UI saves it.
   */
  private function setInlineText($id, $content, $suggestion_text) {
    $inline = $this->loadInline($id)->newInlineCommentObject();
    $state = $inline->getContentState()
      ->setContentText($content)
      ->setContentSuggestionText($suggestion_text);
    $inline
      ->setContentState($state)
      ->setCommittedContentState($state)
      ->save();
  }

  private function loadInline($id) {
    return id(new DifferentialTransactionComment())->load($id);
  }

  private function loadDraft(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    return PhabricatorVersionedDraft::loadDraft(
      $revision->getPHID(),
      $viewer->getPHID());
  }

  private function hasDraft(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    $revision = clone $revision;
    PhabricatorDraftEngine::attachDrafts($viewer, array($revision));
    return $revision->getHasDraft($viewer);
  }

  private function callConduit(
    PhabricatorUser $viewer,
    $method,
    array $params) {

    return id(new ConduitCall($method, $params))
      ->setUser($viewer)
      ->execute();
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
EODIFF;

    return $this->generateNewTestRevision(
      $author,
      $this->generateNewTestDiff($author, $raw_diff));
  }

}
