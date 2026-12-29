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

  const INLINE_MODE_ADD = 'add';
  const INLINE_MODE_REPLACE = 'replace';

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

Like the web UI, this method converts CRLF and lone CR line endings to LF
in `comment`, inline `content` and `suggestionText`.

Every change is checked before any is made, so a call with a mistake changes
nothing. The two databases commit separately, so a database failure during
commit may leave partial changes. With only `revisionID`, nothing changes.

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
    An explicit replacement also sets or clears the label even when the
    text is identical. Omit the label to clear it. A create retry with
    identical text leaves the label alone.
    Replacing with an empty `comment` empties the comment box.
  - `inlines` (list): New draft inline comments. Each takes the same value as
    an `inline` transaction of `differential.revision.edit`, which publishes
    it instead. As in the web UI, the inline comments of the revision's author
    start out as done.
  - `inlineMode` (string): With `add`, the default, `inlines` are added to
    your draft inline comments. With `replace`, they replace the ones which
    still have the same `label`. If another replacement holds the lock for
    15 seconds, the call returns `ERR-DRAFT-BUSY` without making changes.
    You can retry the request.
  - `deleteInlineIDs` (list<int>): IDs of your draft inline comments to delete,
    as the web UI does, so "Undo" can restore them.

You can set both modes in one call. The defaults are `create` and `add`.

| `commentMode` | `inlineMode` | Comment box | Inline drafts |
| --- | --- | --- | --- |
| `create` | `add` | Protect other text | Add |
| `create` | `replace` | Protect other text | Refresh matching label |
| `append` | `add` | Append text | Add |
| `append` | `replace` | Append text | Refresh matching label |
| `replace` | `add` | Overwrite text | Add |
| `replace` | `replace` | Overwrite text | Refresh matching label |

Omitting `comment` leaves the comment box alone in every mode. With
`inlineMode` set to `replace`, a `label` is required. Omitting `inlines`
then removes all your matching inline drafts on this revision.

Choose a stable label for each workflow, such as `moz-phab:review`.
Two clients using the same account and label on the same revision can
replace each other's drafts. Labels grant no permissions. To find your
drafts, pass only `revisionID` and filter the returned `commentLabel` and
inline `label` values locally. Passing `label` does not filter the result.
There is no cross-revision label search or label history.

The result is your unsubmitted review after the changes:

  - `comment`: The text of the comment box.
  - `commentLabel`: The label of the call which saved that text, while it is
    unchanged, or null.
  - `previousComment`: The text of the comment box before the call.
  - `previousCommentLabel`: The label of that text before the call, or null.
  - `actions`: The actions selected below the comment box, like
    `{"type": "accept", "value": true}`.
  - `inlines`: Your draft inline comments, as submitting your review would
    publish them, including text changed in an inline editor left open. Each
    has an `id`, a `phid`, and the `label` of the call which saved it, while
    it is unchanged, or null. Its location, `content` and `suggestionText` are
    in the shape `transaction.search` reports for published inline comments.
    To send one in `inlines`, leave out `id`, `phid` and `label`, give `diff`
    as its ID or PHID, and leave out the location of a reply.

To offer "Restore comment", keep `previousComment` and `previousCommentLabel`
from the write response. Send the previous text as `comment` with `commentMode`
set to `replace`, and use the previous label as `label` if present. Omit the
label otherwise. This overwrites any newer text, so confirm with the reviewer
before restoring. A later read returns the current state, not a history.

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
      'ERR-DRAFT-BUSY' => pht(
        'Another request is replacing your drafts. Retry this request.'),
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
      DifferentialReviewDraftEditor::MODE_CREATE,
      DifferentialReviewDraftEditor::MODE_APPEND,
      DifferentialReviewDraftEditor::MODE_REPLACE,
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

    $revision_id = DifferentialInlineCommentEditType::readPositiveInt(
      $request->getValue('revisionID'));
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

    $label = $request->getValue('label');
    if ($label !== null && (!is_string($label) || !strlen($label))) {
      throw new ConduitException('ERR-BAD-LABEL');
    }

    $mode = $request->getValue(
      'commentMode',
      DifferentialReviewDraftEditor::MODE_CREATE);
    $content = $request->getValue('comment');
    if (!in_array($mode, self::getCommentModes(), true) ||
        ($content !== null && !is_string($content))) {
      throw new ConduitException('ERR-BAD-COMMENT');
    }

    $new_inlines = $this->readNewInlines($request, $viewer, $revision);
    $delete_ids = $this->readInlineIDsToDelete($request);
    $replace = ($this->readInlineMode($request, $label) ===
      self::INLINE_MODE_REPLACE);

    if ($content === null && !$new_inlines && !$delete_ids && !$replace) {
      $draft = PhabricatorVersionedDraft::loadDraft(
        $revision->getPHID(),
        $viewer_phid);
      $before = DifferentialReviewDraftEditor::readCommentDraft($draft);
    } else {
      list($draft, $before) = id(new DifferentialReviewDraftEditor())->apply(
        $viewer,
        $revision,
        $content,
        $mode,
        $new_inlines,
        $delete_ids,
        $label,
        $replace);
    }

    return $this->newResult($viewer, $revision, $draft, $before);
  }

  /**
   * Describe the viewer's unsubmitted review after the call.
   */
  private function newResult(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $draft,
    array $before) {

    list($previous, $previous_label) = $before;
    list($comment, $comment_label) =
      DifferentialReviewDraftEditor::readCommentDraft($draft);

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
      'commentLabel' => $comment_label,
      'previousComment' => $previous,
      'previousCommentLabel' => $previous_label,
      'actions' => $actions,
      'inlines' => $this->describeInlines(
        $viewer,
        $this->loadInlineDrafts($viewer, $revision)),
    );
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
      $value = DifferentialInlineCommentEditType::readPositiveInt($value);
      if (!$value) {
        throw $not_ids;
      }
      $ids[$value] = $value;
    }

    return $ids;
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
        'label' => DifferentialReviewDraftEditor::getInlineLabel($inline),
      );
    }

    return $results;
  }

}
