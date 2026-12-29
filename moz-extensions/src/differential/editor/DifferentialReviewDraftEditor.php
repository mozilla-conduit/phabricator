<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Apply a validated Conduit request to the reviewer's pending review.
 */
final class DifferentialReviewDraftEditor extends Phobject {

  const MODE_CREATE = 'create';
  const MODE_APPEND = 'append';
  const MODE_REPLACE = 'replace';

  // The label of the call which saved a draft, and a digest of what it said,
  // to tell when it has been changed since.
  const KEY_SAVED = 'conduit.saved';

  public function apply(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $content,
    $mode,
    array $new_inlines,
    array $delete_ids,
    $label,
    $replace) {

    // A row lock alone can not serialize replacements of an empty set.
    $lock = null;
    if ($replace) {
      $lock = PhabricatorGlobalLock::newLock(
        'differential.editdrafts',
        array(
          'revision' => $revision->getPHID(),
          'viewer' => $viewer->getPHID(),
        ));
      try {
        $lock->lock(15);
      } catch (PhutilLockException $ex) {
        throw new ConduitException('ERR-DRAFT-BUSY');
      }
    }

    try {
      return $this->applyChanges(
        $viewer,
        $revision,
        $content,
        $mode,
        $new_inlines,
        $delete_ids,
        $label,
        $replace);
    } finally {
      if ($lock) {
        $lock->unlock();
      }
    }
  }

  private function applyChanges(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $content,
    $mode,
    array $new_inlines,
    array $delete_ids,
    $label,
    $replace) {

    $viewer_phid = $viewer->getPHID();
    $draft_storage = new PhabricatorVersionedDraft();
    $draft_open = false;
    $revision->openTransaction();
    $revision_open = true;
    try {
      // Purging an inline editor writes to the draft database, even when
      // the request leaves the main comment alone.
      if ($content !== null || $delete_ids || $replace) {
        $draft_storage->openTransaction();
        $draft_open = true;
      }

      // Lock inline rows before the comment box, as submission does.
      $old_inlines = $this->lockInlinesToDelete(
        $viewer,
        $revision,
        $delete_ids,
        $replace ? $label : null);

      if ($content !== null) {
        $draft_storage->beginReadLocking();
      }
      try {
        $draft = PhabricatorVersionedDraft::loadDraft(
          $revision->getPHID(),
          $viewer_phid);
      } finally {
        if ($content !== null) {
          $draft_storage->endReadLocking();
        }
      }

      // Keep both values from the same read so a client can offer to
      // restore the comment and its label after an overwrite.
      $before = self::readCommentDraft($draft);
      list($previous, $previous_label) = $before;
      list($comment, $is_whole_comment) = $this->readComment(
        $content,
        $mode,
        $previous,
        $previous_label,
        $label);

      // Only an explicit replacement can claim or release unchanged text.
      // Compare the stored marker too. Even an invalidated label could
      // otherwise reappear if the reviewer later restores its old text.
      $saved = null;
      if ($label !== null && $is_whole_comment && strlen($comment)) {
        $saved = self::newSaved($label, array($comment));
      }
      $marker = $draft ? $draft->getProperty(self::KEY_SAVED) : null;
      $relabel = ($mode === self::MODE_REPLACE && $saved !== $marker);
      if ($comment === $previous && !$relabel) {
        $comment = null;
      }
      if ($comment !== null) {
        PhabricatorPolicyFilter::requireCanInteract($viewer, $revision);
      }

      $this->saveInlines($viewer_phid, $revision, $new_inlines, $label);
      $this->deleteInlines($viewer_phid, $old_inlines);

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

        // Only the text and its label change: the draft action and attached
        // files stay.
        $draft
          ->setProperty('comment', $comment)
          ->setProperty(self::KEY_SAVED, $saved)
          ->save();
      }

      // Show the revision in the viewer's "Drafts" queries, or take it out
      // if the review no longer has anything to submit.
      if ($comment !== null || $old_inlines || $new_inlines) {
        $revision->newDraftEngine()
          ->setObject($revision)
          ->setViewer($viewer)
          ->synchronize();
      }

      // These databases commit separately. A failure of the second commit
      // can leave the inline changes committed. saveTransaction() consumes
      // its transaction depth even when COMMIT throws.
      $revision_open = false;
      $revision->saveTransaction();
      if ($draft_open) {
        $draft_open = false;
        $draft_storage->saveTransaction();
      }
    } finally {
      try {
        // Losing a connection can also clear its transaction depth.
        if ($draft_open &&
            $draft_storage->establishConnection('w')->isInsideTransaction()) {
          $draft_storage->killTransaction();
        }
      } finally {
        if ($revision_open &&
            $revision->establishConnection('w')->isInsideTransaction()) {
          $revision->killTransaction();
        }
      }
    }

    return array($draft, $before);
  }

  // Match AphrontRequest::getStr() before comparing, storing or hashing a
  // draft. An unchanged browser save must not invalidate the label.
  private static function normalizeNewlines($text) {
    return str_replace(array("\r\n", "\r"), "\n", $text);
  }

  private function saveInlines(
    $viewer_phid,
    DifferentialRevision $revision,
    array $new_inlines,
    $label) {

    foreach ($new_inlines as $inline) {
      $state = $inline->getContentState();
      $state->setContentText(
        self::normalizeNewlines($state->getContentText()));
      if ($state->getContentHasSuggestion()) {
        $state->setContentSuggestionText(
          self::normalizeNewlines($state->getContentSuggestionText()));
      }

      // The browser compares subsequent edits with the committed state.
      $inline
        ->setAuthorPHID($viewer_phid)
        ->setContentState($state)
        ->setCommittedContentState($state);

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
  }

  private function deleteInlines($viewer_phid, array $old_inlines) {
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
  }

  /**
   * Read the text of the comment box from its draft, and the label of the
   * call which saved it, while it says what that call saved.
   */
  public static function readCommentDraft($draft) {

    if (!$draft) {
      return array('', null);
    }

    $comment = (string)$draft->getProperty('comment', '');
    $label = self::readLabel(
      $draft->getProperty(self::KEY_SAVED),
      array($comment));

    return array($comment, strlen($comment) ? $label : null);
  }

  /**
   * Return the new text of the comment box, or null to leave it alone, and
   * whether the call wrote all of it.
   */
  private function readComment(
    $content,
    $mode,
    $previous,
    $previous_label,
    $label) {

    if ($content === null) {
      return array(null, false);
    }

    $content = self::normalizeNewlines($content);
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

    return array($comment, $is_whole);
  }

  private function lockInlinesToDelete(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $given_ids,
    $replace_label) {

    if (!$given_ids && $replace_label === null) {
      return array();
    }

    // Discover candidates under the replacement lock. Explicit IDs may
    // include previously deleted drafts, so retrying a deletion is harmless.
    $storage = new DifferentialTransactionComment();
    $conn = $storage->establishConnection('w');
    $where = array();
    if ($given_ids) {
      $where[] = qsprintf($conn, 'id IN (%Ld)', $given_ids);
    }
    if ($replace_label !== null) {
      $where[] = qsprintf($conn, 'isDeleted = 0');
    }

    $storage->beginReadLocking();
    try {
      $rows = $storage->loadAllWhere(
        'revisionPHID = %s AND authorPHID = %s
          AND transactionPHID IS NULL AND changesetID IS NOT NULL
          AND (%Q)',
        $revision->getPHID(),
        $viewer->getPHID(),
        qsprintf($conn, '%LO', $where));
    } finally {
      $storage->endReadLocking();
    }

    $rows = mpull($rows, null, 'getID');
    foreach ($given_ids as $id) {
      if (!isset($rows[$id])) {
        throw id(new ConduitException('ERR-BAD-INLINE'))
          ->setErrorDescription(
            pht(
              'Inline comment %d is not your unsubmitted draft on D%d.',
              $id,
              $revision->getID()));
      }
    }

    $result = array_intersect_key($rows, $given_ids);
    $candidates = array();
    foreach (array_diff_key($rows, $given_ids) as $id => $row) {
      $saved = $row->getAttribute(self::KEY_SAVED);
      if (is_array($saved) && idx($saved, 'label') === $replace_label) {
        $candidates[$id] = $row;
      }
    }
    if (!$candidates) {
      return $result;
    }

    // Compare the editor state that submission would publish. Keep the
    // original storage rows intact so Undo restores their saved content.
    $editors = mpull($candidates, 'newInlineCommentObject');
    $draft_storage = new PhabricatorVersionedDraft();
    $draft_storage->beginReadLocking();
    try {
      PhabricatorInlineComment::loadAndAttachVersionedDrafts(
        $viewer,
        $editors);
    } finally {
      $draft_storage->endReadLocking();
    }

    foreach ($editors as $id => $editor) {
      $state = $editor->getContentStateForEdit($viewer);
      if ($state->isEmptyContentState()) {
        continue;
      }
      $effective = clone $candidates[$id];
      $effective->newInlineCommentObject()->setContentState($state);
      if (self::getInlineLabel($effective) === $replace_label) {
        $result[$id] = $candidates[$id];
      }
    }

    return $result;
  }

  private static function getInlineText(
    DifferentialTransactionComment $inline) {

    return array(
      $inline->getContent(),
      $inline->getSuggestionText(),
    );
  }

  public static function getInlineLabel(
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
