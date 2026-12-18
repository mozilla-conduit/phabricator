<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Read and change the caller's unsubmitted review on a revision: the text of
 * the comment box, and their draft inline comments.
 *
 * A client can prepare a whole review this way, for the reviewer to check and
 * submit in the browser, and save it again in one call, in place of what it
 * saved before. Every change is checked before any is made, so a call with a
 * mistake changes nothing.
 */
final class DifferentialEditDraftsConduitAPIMethod
  extends DifferentialConduitAPIMethod {

  const MODE_CREATE = 'create';
  const MODE_APPEND = 'append';
  const MODE_REPLACE = 'replace';

  const INLINE_MODE_ADD = 'add';
  const INLINE_MODE_REPLACE = 'replace';

  // The label of the call which saved a draft, and a digest of what it said,
  // to tell when it has been changed since.
  const KEY_SAVED = 'conduit.saved';

  public function getAPIMethodName() {
    return 'differential.editdrafts';
  }

  public function getMethodStatus() {
    return self::METHOD_STATUS_UNSTABLE;
  }

  public function getMethodSummary() {
    return pht(
      'Read or change your unsubmitted review on a Differential revision.');
  }

  public function getMethodDescription() {
    return pht(<<<EOREMARKUP
Read or change your unsubmitted review on a Differential revision: the text of
the comment box, and your draft inline comments. Only you can see them, until
you submit your review in the web UI, or with `differential.createcomment` and
`attach_inlines`.

Every change is checked before any is made, so a call with a mistake changes
nothing. With only `revisionID`, nothing changes.

  - `label` (string): A label for the comment and the inline comments the call
    saves, such as the name of your client. They keep it as long as they say
    what the call saved, so a later call with the same label can replace them,
    without discarding changes made in the browser. A comment appended to text
    without the label gets no label.
  - `comment` (string): New text for the comment box, saved like the text you
    type in the web UI. A selected action and attached files are kept.
  - `commentMode` (string): What to do when the comment box already says
    something else. With `create`, the default, the call fails with
    `ERR-DRAFT-EXISTS`, so text typed in the browser is never discarded unless
    you ask, but text an earlier call with the same `label` saved is replaced.
    `append` adds `comment` after the text, and `replace` overwrites it.
    Replacing with an empty `comment` empties the comment box.
  - `inlines` (list): New draft inline comments. Each takes the same value as
    an `inline` transaction of `differential.revision.edit`, which publishes
    it instead. As in the web UI, the inline comments of the revision's author
    start out as done.
  - `inlineMode` (string): With `add`, the default, `inlines` are added to
    your draft inline comments. With `replace`, they replace the ones which
    still have the same `label`.
  - `deleteInlineIDs` (list<int>): IDs of your draft inline comments to delete,
    as the web UI does, so "Undo" can restore them.

The result is your unsubmitted review after the changes:

  - `comment`: The text of the comment box.
  - `commentLabel`: The label of the call which saved that text, while it is
    unchanged, or null.
  - `previousComment`: The text of the comment box before the call.
  - `actions`: The actions selected below the comment box, like
    `{"type": "accept", "value": true}`.
  - `inlines`: Your draft inline comments, as submitting your review would
    publish them, including text changed in an inline editor left open. Each
    has an `id`, a `phid`, and the `label` of the call which saved it, while
    it is unchanged, or null. Its location, `content` and `suggestionText` are
    in the shape `transaction.search` reports for published inline comments.
    To send one in `inlines`, leave out `id`, `phid` and `label`, give `diff`
    as its ID or PHID, and leave out the location of a reply.

A revision page you have open keeps its old text in the comment box, and saves
it over these changes if you type in it, so reload it first.
EOREMARKUP
      );
  }

  protected function defineParamTypes() {
    $comment_modes = $this->formatStringConstants(self::getCommentModes());
    $inline_modes = $this->formatStringConstants(self::getInlineModes());

    return array(
      'revisionID' => 'required revisionid',
      'label' => 'optional string',
      'comment' => 'optional string',
      'commentMode' => 'optional '.$comment_modes,
      'inlines' => 'optional list<map<string, wild>>',
      'inlineMode' => 'optional '.$inline_modes,
      'deleteInlineIDs' => 'optional list<int>',
    );
  }

  protected function defineReturnType() {
    return 'nonempty dict';
  }

  protected function defineErrorTypes() {
    return array(
      'ERR-BAD-REVISION' => pht('Bad revision ID.'),
      'ERR-BAD-LABEL' => pht('The label is not a nonempty string.'),
      'ERR-BAD-COMMENT' => pht(
        'The comment is not a string, or the comment mode is not one of '.
        '"create", "append" or "replace".'),
      'ERR-DRAFT-EXISTS' => pht(
        'You already have a different comment in the comment box. Pass '.
        'comment mode "append" or "replace" to change it.'),
      'ERR-BAD-INLINE' => pht(
        'A new inline comment or the inline mode is not valid, or an inline '.
        'comment to delete is not your unsubmitted draft on this revision.'),
    );
  }

  private static function getCommentModes() {
    return array(
      self::MODE_CREATE,
      self::MODE_APPEND,
      self::MODE_REPLACE,
    );
  }

  private static function getInlineModes() {
    return array(
      self::INLINE_MODE_ADD,
      self::INLINE_MODE_REPLACE,
    );
  }

  protected function execute(ConduitAPIRequest $request) {
    $viewer = $request->getUser();
    $viewer_phid = $viewer->getPHID();

    $revision_id = (int)$request->getValue('revisionID');
    $revision = null;
    if ($revision_id > 0) {
      $revision = id(new DifferentialRevisionQuery())
        ->setViewer($viewer)
        ->withIDs(array($revision_id))
        ->executeOne();
    }
    if (!$revision) {
      throw new ConduitException('ERR-BAD-REVISION');
    }

    // This is the draft the web UI restores into the comment box.
    $draft = PhabricatorVersionedDraft::loadDraft(
      $revision->getPHID(),
      $viewer_phid);
    list($previous, $previous_label) = self::readCommentDraft($draft);

    // Check every change before making any.
    $label = $request->getValue('label');
    if ($label !== null && (!is_string($label) || !strlen($label))) {
      throw new ConduitException('ERR-BAD-LABEL');
    }

    list($comment, $is_whole_comment) = $this->readComment(
      $request,
      $previous,
      $previous_label,
      $label);
    if ($comment !== null) {
      // The web UI refuses comments on revisions the viewer can not interact
      // with, so refuse to prepare one here.
      PhabricatorPolicyFilter::requireCanInteract($viewer, $revision);
    }

    $new_inlines = $this->readNewInlines($request, $viewer, $revision);
    $delete_ids = $this->readInlineIDsToDelete($request);
    $labelled_ids = array();
    if ($this->readInlineMode($request, $label) === self::INLINE_MODE_REPLACE) {
      foreach ($this->loadInlineDrafts($viewer, $revision) as $inline) {
        if (self::getInlineLabel($inline) === $label) {
          $labelled_ids[$inline->getID()] = (int)$inline->getID();
        }
      }
    }

    if ($comment === null && !$new_inlines && !$delete_ids && !$labelled_ids) {
      return $this->newResult($viewer, $revision, $draft, $previous);
    }

    // The browser can save the comment box or an inline comment, or submit
    // the review, between the reads above and the writes below. Read what the
    // call changes again under locks, and check it again, before writing
    // anything. Take the inline comments first and the comment box last, as
    // submitting a review does, so neither waits for the other forever.
    $draft_storage = new PhabricatorVersionedDraft();
    $is_draft_locked = false;
    $revision->openTransaction();
    try {
      $old_inlines = $this->lockInlinesToDelete(
        $viewer,
        $revision,
        $delete_ids,
        $labelled_ids,
        $label);

      if ($comment !== null) {
        $draft_storage->openTransaction();
        $is_draft_locked = true;

        $draft_storage->beginReadLocking();
        try {
          $draft = PhabricatorVersionedDraft::loadDraft(
            $revision->getPHID(),
            $viewer_phid);
        } finally {
          $draft_storage->endReadLocking();
        }

        list($previous, $previous_label) = self::readCommentDraft($draft);
        list($comment, $is_whole_comment) = $this->readComment(
          $request,
          $previous,
          $previous_label,
          $label);
      }

      foreach ($new_inlines as $inline) {
        // Save the draft the way the web UI does. Recording the saved state
        // lets the browser tell whether an edit to the draft changed
        // anything.
        $inline
          ->setAuthorPHID($viewer_phid)
          ->setCommittedContentState($inline->getContentState());

        // The web UI marks the inlines of the revision's author as done.
        if ($viewer_phid === $revision->getAuthorPHID()) {
          $inline->setFixedState(PhabricatorInlineComment::STATE_DRAFT);
        }

        if ($label !== null) {
          $storage = $inline->getStorageObject();
          $storage->setAttribute(
            self::KEY_SAVED,
            self::newSaved($label, self::getInlineText($storage)));
        }

        $inline->save();
      }

      foreach ($old_inlines as $storage) {
        // Delete the draft the way the web UI does, which leaves it to be
        // restored with "Undo", and drops the text of an editor left open
        // on it.
        $storage->newInlineCommentObject()
          ->setIsEditing(false)
          ->setIsDeleted(1)
          ->save();

        PhabricatorVersionedDraft::purgeDrafts(
          $storage->getPHID(),
          $viewer_phid);
      }

      if ($comment !== null) {
        // The web UI gives a new draft the ID of the viewer's latest
        // transaction as its version, but only sorts drafts by it, and edits
        // this draft whatever its version.
        if (!$draft) {
          $draft = PhabricatorVersionedDraft::loadOrCreateDraft(
            $revision->getPHID(),
            $viewer_phid,
            0);
        }

        // The label goes on text the call wrote all of. Text it appended to
        // was typed in the browser, and must not be replaced as the call's.
        $saved = null;
        if ($label !== null && $is_whole_comment) {
          $saved = self::newSaved($label, array($comment));
        }

        // Only the text and its label change: the draft action and attached
        // files stay.
        $draft
          ->setProperty('comment', $comment)
          ->setProperty(self::KEY_SAVED, $saved)
          ->save();
      }

      // Show the revision in the viewer's "Drafts" queries, or take it out
      // if the review no longer has anything to submit.
      $revision->newDraftEngine()
        ->setObject($revision)
        ->setViewer($viewer)
        ->synchronize();

      // The comment box is in another database, which this transaction does
      // not cover, so it commits separately, just after the inline comments.
      $revision->saveTransaction();
      if ($is_draft_locked) {
        $draft_storage->saveTransaction();
      }
    } catch (Exception $ex) {
      if ($is_draft_locked) {
        $draft_storage->killTransaction();
      }
      $revision->killTransaction();
      throw $ex;
    }

    return $this->newResult($viewer, $revision, $draft, $previous);
  }

  /**
   * Read the text of the comment box from its draft, and the label of the
   * call which saved it, while it says what that call saved.
   */
  private static function readCommentDraft($draft) {

    if (!$draft) {
      return array('', null);
    }

    $comment = (string)$draft->getProperty('comment', '');
    $label = self::readLabel(
      $draft->getProperty(self::KEY_SAVED),
      array($comment));

    return array($comment, $label);
  }

  /**
   * Describe the viewer's unsubmitted review after the call.
   */
  private function newResult(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $draft,
    $previous) {

    list($comment, $comment_label) = self::readCommentDraft($draft);

    $actions = array();
    if ($draft) {
      foreach ((array)$draft->getProperty('actions', array()) as $action) {
        if (is_array($action) && isset($action['type'])) {
          $actions[] = array(
            'type' => $action['type'],
            'value' => idx($action, 'value'),
          );
        }
      }
    }

    return array(
      'revisionID' => (int)$revision->getID(),
      'comment' => $comment,
      'commentLabel' => strlen($comment) ? $comment_label : null,
      'previousComment' => $previous,
      'actions' => $actions,
      'inlines' => $this->describeInlines(
        $viewer,
        $this->loadInlineDrafts($viewer, $revision)),
    );
  }

  /**
   * Return the new text of the comment box, or null to leave it alone, and
   * whether the call wrote all of it.
   */
  private function readComment(
    ConduitAPIRequest $request,
    $previous,
    $previous_label,
    $label) {

    $mode = $request->getValue('commentMode', self::MODE_CREATE);
    if (!in_array($mode, self::getCommentModes(), true)) {
      throw new ConduitException('ERR-BAD-COMMENT');
    }

    $content = $request->getValue('comment');
    if ($content === null) {
      return array(null, false);
    }
    if (!is_string($content)) {
      throw new ConduitException('ERR-BAD-COMMENT');
    }

    $has_previous = strlen(trim($previous)) > 0;
    $is_own = ($label !== null && $previous_label === $label);
    $is_whole = true;
    switch ($mode) {
      case self::MODE_CREATE:
        // Saving the same text again changes nothing. Other text would
        // discard what the comment box says, unless an earlier call with the
        // same label saved it.
        if (!$has_previous) {
          $comment = $content;
        } else if (trim($previous) === trim($content)) {
          $comment = $previous;
        } else if ($is_own) {
          $comment = $content;
        } else {
          throw new ConduitException('ERR-DRAFT-EXISTS');
        }
        break;
      case self::MODE_APPEND:
        if (!$has_previous) {
          $comment = $content;
        } else if (!strlen(trim($content))) {
          $comment = $previous;
        } else {
          $comment = rtrim($previous)."\n\n".$content;
          $is_whole = $is_own;
        }
        break;
      case self::MODE_REPLACE:
      default:
        $comment = $content;
        break;
    }

    if ($comment === $previous) {
      return array(null, false);
    }

    return array($comment, $is_whole);
  }

  private function readInlineMode(ConduitAPIRequest $request, $label) {
    $mode = $request->getValue('inlineMode', self::INLINE_MODE_ADD);
    if (!in_array($mode, self::getInlineModes(), true)) {
      throw id(new ConduitException('ERR-BAD-INLINE'))
        ->setErrorDescription(
          pht('"inlineMode" must be "add" or "replace".'));
    }

    if ($mode === self::INLINE_MODE_REPLACE && $label === null) {
      throw id(new ConduitException('ERR-BAD-INLINE'))
        ->setErrorDescription(
          pht(
            '"inlineMode" "replace" replaces the inline comments with the '.
            'same "label", so it needs a "label".'));
    }

    return $mode;
  }

  /**
   * Build the new draft inline comments, without saving them.
   */
  private function readNewInlines(
    ConduitAPIRequest $request,
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    $values = $request->getValue('inlines', array());
    if (!is_array($values) || !phutil_is_natural_list($values)) {
      throw id(new ConduitException('ERR-BAD-INLINE'))
        ->setErrorDescription(pht('"inlines" must be a list.'));
    }

    $edit_type = new DifferentialInlineCommentEditType();
    $inlines = array();
    foreach ($values as $key => $value) {
      try {
        $inlines[] = $edit_type->newInlineFromConduit(
          $viewer,
          $revision,
          $value);
      } catch (Exception $ex) {
        throw id(new ConduitException('ERR-BAD-INLINE'))
          ->setErrorDescription(
            pht(
              'Inline comment %d of "inlines": %s',
              $key,
              $ex->getMessage()));
      }
    }

    return $inlines;
  }

  private function readInlineIDsToDelete(ConduitAPIRequest $request) {
    $not_ids = id(new ConduitException('ERR-BAD-INLINE'))
      ->setErrorDescription(
        pht('"deleteInlineIDs" must be a list of inline comment IDs.'));

    $values = $request->getValue('deleteInlineIDs', array());
    if (!is_array($values)) {
      throw $not_ids;
    }

    $ids = array();
    foreach ($values as $value) {
      // Form-encoded calls send numbers as strings.
      if (is_string($value) && ctype_digit($value)) {
        $value = (int)$value;
      }
      if (!is_int($value)) {
        throw $not_ids;
      }
      $ids[$value] = $value;
    }

    return $ids;
  }

  /**
   * Load the inline comments to delete, locking them until the transaction
   * ends, so the browser can not submit or change them before they are
   * deleted. Each ID the caller gave must be their unsubmitted draft on the
   * revision. A draft found by its label is left alone if it was submitted,
   * deleted or changed since.
   */
  private function lockInlinesToDelete(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $given_ids,
    array $labelled_ids,
    $label) {

    $ids = $given_ids + $labelled_ids;
    if (!$ids) {
      return array();
    }

    // Load the rows themselves, as the policy-aware query can not lock them.
    $storage = new DifferentialTransactionComment();
    $storage->beginReadLocking();
    try {
      $inlines = $storage->loadAllWhere('id IN (%Ld)', $ids);
    } finally {
      $storage->endReadLocking();
    }
    $inlines = mpull($inlines, null, 'getID');

    $result = array();
    foreach ($ids as $id) {
      $inline = idx($inlines, $id);
      $is_draft = $inline &&
        $inline->getRevisionPHID() === $revision->getPHID() &&
        $inline->getAuthorPHID() === $viewer->getPHID() &&
        !$inline->getTransactionPHID();

      if (isset($given_ids[$id])) {
        // As in the web UI, an inline comment which is already deleted can
        // be deleted again, so a client can retry a call which timed out.
        if (!$is_draft) {
          throw id(new ConduitException('ERR-BAD-INLINE'))
            ->setErrorDescription(
              pht(
                'Inline comment %d is not your unsubmitted draft on D%d.',
                $id,
                $revision->getID()));
        }
        $result[$id] = $inline;
      } else if ($is_draft &&
        !$inline->getIsDeleted() &&
        self::getInlineLabel($inline) === $label) {
        $result[$id] = $inline;
      }
    }

    return $result;
  }

  /**
   * Load the inline comments that submitting the viewer's review would
   * publish, as the web UI would, to read them but not to save them.
   */
  private function loadInlineDrafts(
    PhabricatorUser $viewer,
    DifferentialRevision $revision) {

    // This is the query of newAutomaticInlineTransactions(), which publishes
    // what an editor the viewer left open on an inline shows, and leaves out
    // deleted and empty drafts.
    $inlines = id(new DifferentialDiffInlineCommentQuery())
      ->setViewer($viewer)
      ->withRevisionPHIDs(array($revision->getPHID()))
      ->withPublishableComments(true)
      ->needAppliedDrafts(true)
      ->needReplyToComments(true)
      ->execute();

    return msort($inlines, 'getID');
  }

  private function describeInlines(PhabricatorUser $viewer, array $inlines) {
    if (!$inlines) {
      return array();
    }

    $changesets = id(new DifferentialChangesetQuery())
      ->setViewer($viewer)
      ->withIDs(mpull($inlines, 'getChangesetID'))
      ->execute();
    $changesets = mpull($changesets, null, 'getID');

    $results = array();
    foreach ($inlines as $inline) {
      // Without its changeset, an inline has no location to report.
      $changeset = idx($changesets, $inline->getChangesetID());
      if (!$changeset) {
        continue;
      }
      $diff = $changeset->getDiff();

      // The location is in the shape of "transaction.search".
      $results[] = array(
        'id' => (int)$inline->getID(),
        'phid' => $inline->getPHID(),
        'diff' => array(
          'id' => (int)$diff->getID(),
          'phid' => $diff->getPHID(),
        ),
        'path' => $changeset->getDisplayFilename(),
        'line' => (int)$inline->getLineNumber(),
        'length' => (int)$inline->getLineLength() + 1,
        'isNewFile' => (bool)$inline->getIsNewFile(),
        'replyToCommentPHID' => $inline->getReplyToCommentPHID(),
        'content' => $inline->getContent(),
        'suggestionText' => $inline->getSuggestionText(),
        'label' => self::getInlineLabel($inline),
      );
    }

    return $results;
  }

  private static function getInlineText(
    DifferentialTransactionComment $inline) {

    return array(
      $inline->getContent(),
      $inline->getSuggestionText(),
    );
  }

  private static function getInlineLabel(
    DifferentialTransactionComment $inline) {

    return self::readLabel(
      $inline->getAttribute(self::KEY_SAVED),
      self::getInlineText($inline));
  }

  /**
   * Record the label a call saved a draft with, and a digest of what the draft
   * said, rather than a copy which would outlive it.
   */
  private static function newSaved($label, array $text) {
    return array(
      'label' => $label,
      'digest' => PhabricatorHash::digestForIndex(phutil_json_encode($text)),
    );
  }

  /**
   * Return the label a draft was saved with, if it still says what it said
   * then.
   */
  private static function readLabel($saved, array $text) {
    if (!is_array($saved)) {
      return null;
    }

    $digest = PhabricatorHash::digestForIndex(phutil_json_encode($text));
    if (idx($saved, 'digest') !== $digest) {
      return null;
    }

    return idx($saved, 'label');
  }

}
