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

    // Include a magnifying glass to exercise four-byte UTF-8 storage.
    $comment = "Please fix the spelling. \u{1F50D}\n";
    $result = $this->editDrafts($reviewer, $revision, array(
      'comment' => $comment,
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
    $this->assertEqual($comment, $result['comment']);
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
        'previousCommentLabel' => null,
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
    $this->assertEqual('review-tool', $result['previousCommentLabel']);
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
    $edited = $this->readDrafts($reviewer, $revision);
    $this->assertEqual(null, $edited['commentLabel']);
    $this->assertEqual(null, $edited['previousCommentLabel']);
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
    $this->assertEqual(null, $result['previousCommentLabel']);
    $empty = $this->readDrafts($reviewer, $revision);
    $this->assertEqual(null, $empty['previousCommentLabel']);
  }

  public function testBrowserRoundTripPreservesLabels() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $params = array(
      'label' => 'tool',
      'comment' => "One.\r\nTwo.\rThree.",
      'inlines' => array(
        $this->newInline(1, "First.\r\nSecond.\r") + array(
          'suggestionText' => "pear\r\nplum\r",
        ),
      ),
    );
    $result = $this->editDrafts($reviewer, $revision, $params);
    $inline = head($result['inlines']);

    // Pass the original input through the same readers as a browser save.
    $request = id(new AphrontRequest('example.com', '/'))
      ->setRequestData(array(
        'comment' => $params['comment'],
        'text' => $params['inlines'][0]['content'],
        'hasSuggestion' => true,
        'suggestionText' => $params['inlines'][0]['suggestionText'],
      ));
    $this->loadDraft($reviewer, $revision)
      ->setProperty('comment', $request->getStr('comment'))
      ->save();
    $editor = $this->loadInline($inline['id'])->newInlineCommentObject();
    $state = $editor->newContentStateFromRequest($request);
    $editor
      ->setContentState($state)
      ->setCommittedContentState($state)
      ->save();

    $read = $this->readDrafts($reviewer, $revision);
    $this->assertEqual($result['comment'], $read['comment']);
    $this->assertEqual('tool', $read['commentLabel']);
    $this->assertEqual('tool', $read['inlines'][0]['label']);
    $this->assertEqual("One.\nTwo.\nThree.", $result['comment']);
    $this->assertEqual("First.\nSecond.\n", $inline['content']);
    $this->assertEqual("pear\nplum\n", $inline['suggestionText']);

    // Losing the comment label would make this create fail with
    // ERR-DRAFT-EXISTS. Losing only the inline label would leave a
    // duplicate after replacement.
    $params['comment'] = 'Updated.';
    $params['inlineMode'] = 'replace';
    $result = $this->editDrafts($reviewer, $revision, $params);
    $this->assertEqual('Updated.', $result['comment']);
    $this->assertEqual(1, count($result['inlines']));
    $this->assertTrue($inline['id'] !== $result['inlines'][0]['id']);
  }

  public function testReplaceChangesOnlyTheLabel() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $same = array('comment' => 'Same text.');
    $this->editDrafts($reviewer, $revision, $same);

    // A create retry can not claim the reviewer's text.
    $tool = $same + array('label' => 'tool');
    $result = $this->editDrafts($reviewer, $revision, $tool);
    $this->assertEqual(null, $result['commentLabel']);

    $replace = array('commentMode' => 'replace');
    $result = $this->editDrafts($reviewer, $revision, $replace + $tool);
    $this->assertEqual(null, $result['previousCommentLabel']);
    $this->assertEqual('tool', $result['commentLabel']);
    $changed = $this->editDrafts($reviewer, $revision, array(
      'label' => 'tool',
      'comment' => 'Updated.',
    ));
    $this->assertEqual('Updated.', $changed['comment']);

    // Give the same text a different label, then remove the label.
    $result = $this->editDrafts($reviewer, $revision, array(
      'commentMode' => 'replace',
      'comment' => 'Updated.',
      'label' => 'other',
    ));
    $this->assertEqual('tool', $result['previousCommentLabel']);
    $this->assertEqual('other', $result['commentLabel']);
    $result = $this->editDrafts($reviewer, $revision, $replace + array(
      'comment' => 'Updated.',
    ));
    $this->assertEqual('other', $result['previousCommentLabel']);
    $this->assertEqual(null, $result['commentLabel']);
    $this->assertConduitError('ERR-DRAFT-EXISTS', $reviewer, $revision, array(
      'label' => 'other',
      'comment' => 'Again.',
    ));

    // A browser edit hides a label but leaves its marker in storage.
    // Explicitly clearing it must also prevent the old label resurfacing.
    $this->editDrafts($reviewer, $revision, $replace + $tool);
    $this->loadDraft($reviewer, $revision)
      ->setProperty('comment', 'Browser edit.')
      ->save();
    $this->editDrafts($reviewer, $revision, $replace + array(
      'comment' => 'Browser edit.',
    ));
    $this->loadDraft($reviewer, $revision)
      ->setProperty('comment', $same['comment'])
      ->save();
    $restored = $this->readDrafts($reviewer, $revision);
    $this->assertEqual(null, $restored['commentLabel']);
  }

  public function testRestorePreviousComment() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    foreach (array('first-tool', null) as $label) {
      $reviewer = $this->generateNewTestUser();
      $this->editDrafts($reviewer, $revision, array(
        'comment' => 'Original.',
        'commentMode' => 'replace',
        'label' => $label,
      ));
      $changed = $this->editDrafts($reviewer, $revision, array(
        'comment' => 'Replacement.',
        'commentMode' => 'replace',
        'label' => 'second-tool',
      ));
      $this->assertEqual('Original.', $changed['previousComment']);
      $this->assertEqual($label, $changed['previousCommentLabel']);
      $this->assertEqual('second-tool', $changed['commentLabel']);

      $restored = $this->editDrafts($reviewer, $revision, array(
        'comment' => $changed['previousComment'],
        'commentMode' => 'replace',
        'label' => $changed['previousCommentLabel'],
      ));
      $this->assertEqual('Original.', $restored['comment']);
      $this->assertEqual($label, $restored['commentLabel']);
      $this->assertEqual('second-tool', $restored['previousCommentLabel']);
    }
  }

  public function testCombinedModes() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    foreach (array('create', 'append', 'replace') as $comment_mode) {
      foreach (array('add', 'replace') as $inline_mode) {
        $reviewer = $this->generateNewTestUser();
        $this->editDrafts($reviewer, $revision, array(
          'label' => 'tool',
          'comment' => 'Before.',
          'inlines' => array($this->newInline(1, 'Old.')),
        ));
        $result = $this->editDrafts($reviewer, $revision, array(
          'label' => 'tool',
          'comment' => 'After.',
          'commentMode' => $comment_mode,
          'inlineMode' => $inline_mode,
          'inlines' => array($this->newInline(2, 'New.')),
        ));

        $this->assertEqual(
          $comment_mode === 'append' ? "Before.\n\nAfter." : 'After.',
          $result['comment']);
        $this->assertEqual(
          $inline_mode === 'add' ? array('Old.', 'New.') : array('New.'),
          ipull($result['inlines'], 'content'));
      }
    }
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
        $this->newInline(1, 'Saved.') + array('suggestionText' => 'pear'),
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

    // Because an inline editor is open, the web UI asks for confirmation
    // before publishing these transactions.
    $editor = id(new DifferentialTransactionEditor())->setActor($reviewer);
    $transactions = $editor->newAutomaticInlineTransactions(
      $revision,
      DifferentialTransaction::TYPE_INLINE,
      new DifferentialDiffInlineCommentQuery());
    $comment = head($transactions)->getComment();
    $this->assertEqual($inline['content'], $comment->getContent());
    $this->assertEqual(
      $inline['suggestionText'],
      $comment->getSuggestionText());
  }

  public function testSubmittedAndDeletedInlinesAreNotDrafts() {
    $author = $this->generateNewTestUser();
    $reviewer = $this->generateNewTestUser();
    $revision = $this->newRevision($author);

    $this->editDrafts($reviewer, $revision, array(
      'comment' => 'Private notes.',
      'inlines' => array($this->newInline(1, 'First.')),
    ));
    $this->callConduit($reviewer, 'differential.createcomment', array(
      'revision_id' => $revision->getID(),
      'message' => 'Submitted.',
      'attach_inlines' => true,
    ));
    $pending = $this->readDrafts($reviewer, $revision);
    $this->assertEqual(array(), $pending['inlines']);
    $this->assertEqual('Private notes.', $pending['comment']);
    $published = $this->callConduit($author, 'transaction.search', array(
      'objectIdentifier' => $revision->getPHID(),
    ));
    $messages = array();
    foreach ($published['data'] as $transaction) {
      if ($transaction['type'] === 'comment') {
        $messages[] = $transaction['comments'][0]['content']['raw'];
      }
    }
    $this->assertEqual(array('Submitted.'), $messages);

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

  public function testReuseDiffAcrossInlineLocations() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $diff = id(new DifferentialDiffQuery())
      ->setViewer($author)
      ->withPHIDs(array($revision->getActiveDiffPHID()))
      ->executeOne();

    $type = new DifferentialInlineCommentEditType();
    $first = $type->newInlineFromConduit(
      $author,
      $revision,
      $this->newInline(1, 'First.'));

    // All three ways of referring to the same diff share one lookup.
    $profiler = PhutilServiceProfiler::getInstance();
    $before = count($profiler->getServiceCallLog());
    $refs = array(
      $diff->getPHID(),
      (int)$diff->getID(),
      (string)$diff->getID(),
      '00'.$diff->getID(),
      null,
    );
    foreach ($refs as $ref) {
      $inline = $type->newInlineFromConduit(
        $author,
        $revision,
        $this->newInline(2, 'Second.') + array('diff' => $ref));
      $this->assertEqual($first->getChangesetID(), $inline->getChangesetID());
    }
    $calls = array_slice($profiler->getServiceCallLog(), $before);
    $this->assertFalse(in_array('query', ipull($calls, 'type'), true));
  }

  public function testInvalidDiffReferences() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $inline = $this->newInline(1, 'Check the diff.');
    $invalid = array('', 0, '00', -1, true, 1.5, array(), str_repeat('9', 30));
    foreach ($invalid as $ref) {
      $this->assertConduitError('ERR-BAD-INLINE', $author, $revision, array(
        'inlines' => array($inline + array('diff' => $ref)),
      ));
    }
  }

  public function testStrictDraftIDs() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $id = (int)$revision->getID();
    $result = $this->editDrafts($author, $revision, array(
      'revisionID' => (string)$id,
      'inlines' => array($this->newInline(1, 'Keep this.')),
    ));
    $inline_id = $result['inlines'][0]['id'];

    $invalid = array(
      $id.'abc',
      $id + 0.5,
      true,
      array($id),
      -1,
      str_repeat('9', 30),
    );
    foreach ($invalid as $bad) {
      $this->assertConduitError('ERR-BAD-REVISION', $author, $revision, array(
        'revisionID' => $bad,
        'comment' => 'Wrong revision.',
      ));
      $this->assertConduitError('ERR-BAD-INLINE', $author, $revision, array(
        'deleteInlineIDs' => array($inline_id, $bad),
      ));
    }
    $this->assertEqual(null, $this->loadDraft($author, $revision));
    $this->assertEqual(0, (int)$this->loadInline($inline_id)->getIsDeleted());
  }

  public function testReplaceAfterConcurrentAutosave() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $result = $this->editDrafts($author, $revision, array(
      'label' => 'tool',
      'inlines' => array($this->newInline(1, 'Original.')),
    ));
    $row = $this->loadInline($result['inlines'][0]['id']);
    $row->newInlineCommentObject()->setIsEditing(true)->save();
    $draft = PhabricatorVersionedDraft::loadOrCreateDraft(
      $row->getPHID(),
      $author->getPHID(),
      $row->getID());

    // Autosave after the inline row is locked, before reading its editor.
    $saved = false;
    $locked = false;
    $observe = function($event, $data) use ($row, $draft, &$saved, &$locked) {
      if ($event !== 'end' || $data['type'] !== 'query') {
        return;
      }
      $sql = $data['query'];
      if (strpos($sql, 'FOR UPDATE') === false) {
        return;
      }
      if (!$saved && strpos($sql, $row->getTableName()) !== false) {
        $saved = true;
        $draft->setProperty('inline.state', array('text' => 'Typed.'))->save();
      } else if (strpos($sql, $draft->getTableName()) !== false) {
        $locked = true;
      }
    };
    $result = $this->observeEdit($observe, $author, $revision, array(
      'label' => 'tool',
      'inlineMode' => 'replace',
    ));
    $this->assertTrue($saved);
    $this->assertTrue($locked);
    $this->assertEqual(array('Typed.'), ipull($result['inlines'], 'content'));
    $this->assertEqual(null, $result['inlines'][0]['label']);
  }

  public function testReplaceWaitsForOtherReplacement() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $params = array('label' => 'tool', 'inlineMode' => 'replace');
    $lock = PhabricatorGlobalLock::newLock(
      'differential.editdrafts',
      array(
        'revision' => $revision->getPHID(),
        'viewer' => $author->getPHID(),
      ));

    // Finish another replacement while this request is acquiring its lock.
    // Both calls started with an empty set of drafts.
    $first = null;
    $observe = function($event, $data) use (
      $author, $revision, $params, $lock, &$first) {
      if ($first === null && $event === 'begin' &&
          $data['type'] === 'lock' && $data['name'] === $lock->getName()) {
        $first = true;
        $first = $this->editDrafts($author, $revision, $params + array(
          'inlines' => array($this->newInline(1, 'First.')),
        ));
      }
    };
    $result = $this->observeEdit($observe, $author, $revision, $params + array(
      'inlines' => array($this->newInline(2, 'Second.')),
    ));
    $this->assertFalse($lock->isLocked());
    $this->assertEqual(array('First.'), ipull($first['inlines'], 'content'));
    $this->assertEqual(array('Second.'), ipull($result['inlines'], 'content'));
  }

  public function testReplacementLockTimeout() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    $params = array(
      'label' => 'tool',
      'inlineMode' => 'replace',
      'inlines' => array($this->newInline(1, 'Retry me.')),
    );

    // Simulate a failed acquisition without waiting for the timeout.
    $observe = function($event, $data) {
      if ($event === 'begin' && $data['type'] === 'lock') {
        throw new PhutilLockException($data['name']);
      }
    };
    $caught = null;
    try {
      $this->observeEdit($observe, $author, $revision, $params);
    } catch (ConduitException $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught instanceof ConduitException);
    $this->assertEqual('ERR-DRAFT-BUSY', $caught->getMessage());
    $before = $this->readDrafts($author, $revision);
    $this->assertEqual(array(), $before['inlines']);

    $result = $this->editDrafts($author, $revision, $params);
    $this->assertEqual(
      array('Retry me.'),
      ipull($result['inlines'], 'content'));
  }

  public function testRollbackAfterEditorPurge() {
    $author = $this->generateNewTestUser();
    $revision = $this->newRevision($author);
    list($id) = $this->addInlines($author, $revision, array('Original.'));
    $row = $this->loadInline($id);
    $row->newInlineCommentObject()->setIsEditing(true)->save();
    $draft = PhabricatorVersionedDraft::loadOrCreateDraft(
      $row->getPHID(),
      $author->getPHID(),
      $id);
    $draft->setProperty('inline.state', array('text' => 'Typed.'))->save();

    $failure = new Exception('Fail after deleting the editor draft.');
    $observe = function($event, $data) use ($draft, $failure) {
      if ($event === 'end' && $data['type'] === 'query' &&
          strpos($data['query'], 'DELETE FROM') !== false &&
          strpos($data['query'], $draft->getTableName()) !== false) {
        throw $failure;
      }
    };
    $caught = null;
    try {
      $this->observeEdit($observe, $author, $revision, array(
        'deleteInlineIDs' => array($id),
      ));
    } catch (Exception $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught === $failure);
    $this->assertEqual(0, (int)$this->loadInline($id)->getIsDeleted());
    $result = $this->readDrafts($author, $revision);
    $this->assertEqual(array('Typed.'), ipull($result['inlines'], 'content'));
  }

  private function observeEdit(
    $callback,
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $params) {

    // The profiler has no removeListener(). Release the callback and all
    // its fixtures as soon as the observed request finishes.
    PhutilServiceProfiler::getInstance()->addListener(
      static function($event, $id, $data) use (&$callback) {
        if ($callback) {
          $callback($event, $data);
        }
      });
    try {
      return $this->editDrafts($viewer, $revision, $params);
    } finally {
      $callback = null;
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
