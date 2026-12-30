<?php

/**
 * Builds a published inline comment transaction from a Conduit value.
 *
 * The value mirrors the "inline" transactions returned by "transaction.search"
 * so callers can read and write inline comments with the same shape.
 * "differential.editdrafts" reads the same value to save a draft instead.
 */
final class DifferentialInlineCommentEditType
  extends PhabricatorEditType {

  private $diffCache = array();
  private $changesetMaps = array();

  public function getTransactionValueFromConduit($value) {
    $field = $this->getEditField();

    return $this->newInlineFromConduit(
      $field->getViewer(),
      $field->getObject(),
      $value);
  }

  /**
   * Build an unsaved inline comment on a revision from a Conduit value.
   */
  public function newInlineFromConduit(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $value) {

    if (!$revision->getID()) {
      throw new Exception(
        pht(
          'Inline comments can not be added while creating a revision. '.
          'Create the revision first, then add inline comments to it.'));
    }

    if (!is_array($value) || ($value && phutil_is_natural_list($value))) {
      throw new Exception(
        pht('Inline comment value must be a dictionary.'));
    }

    $valid_keys = array(
      'diff',
      'path',
      'line',
      'length',
      'isNewFile',
      'content',
      'suggestionText',
      'replyToCommentPHID',
    );
    $unknown_keys = array_diff(array_keys($value), $valid_keys);
    if ($unknown_keys) {
      throw new Exception(
        pht(
          'Inline comment value has unknown keys: %s. Valid keys are: %s.',
          implode(', ', $unknown_keys),
          implode(', ', $valid_keys)));
    }

    $state = DifferentialInlineComment::newContentStateFromConduit(
      idx($value, 'content', ''),
      idx($value, 'suggestionText'));

    $reply_to = null;
    $reply_phid = idx($value, 'replyToCommentPHID');
    if ($reply_phid !== null) {
      if (!is_string($reply_phid)) {
        throw new Exception(
          pht('Inline comment "replyToCommentPHID" must be a string.'));
      }

      $reply_to = id(new DifferentialDiffInlineCommentQuery())
        ->setViewer($viewer)
        ->withRevisionPHIDs(array($revision->getPHID()))
        ->withPHIDs(array($reply_phid))
        ->withPublishedComments(true)
        ->executeOne();
      if (!$reply_to) {
        throw new Exception(
          pht(
            'Inline comment "replyToCommentPHID" ("%s") is not a published '.
            'inline comment on this revision.',
            $reply_phid));
      }
    }

    if ($reply_to) {
      $location = $this->readReplyLocation($reply_to, $value);
    } else {
      $location = $this->readLocation($viewer, $revision, $value);
    }

    $inline = id(new DifferentialInlineComment())
      ->setRevision($revision)
      ->setChangesetID($location['changesetID'])
      ->setIsNewFile((int)$location['isNewFile'])
      ->setLineNumber($location['lineNumber'])
      ->setLineLength($location['lineLength'])
      ->setContentState($state);

    if ($reply_to) {
      $inline->setReplyToCommentPHID($reply_to->getPHID());
    }
    $inline->getStorageObject()->attachReplyToComment($reply_to);

    return $inline;
  }

  /**
   * Put a reply on the same lines as the comment it replies to.
   */
  private function readReplyLocation(
    DifferentialTransactionComment $reply_to,
    array $value) {

    // Like the web UI, keep a reply with its parent so the two stay together
    // when they are ported to other diffs. See T10562.
    $location_keys = array(
      'diff',
      'path',
      'line',
      'length',
      'isNewFile',
    );
    $sent_keys = array_intersect($location_keys, array_keys($value));
    if ($sent_keys) {
      throw new Exception(
        pht(
          'Inline comment replies go on the same lines as the comment they '.
          'reply to, so they can not have these keys: %s.',
          implode(', ', $sent_keys)));
    }

    return array(
      'changesetID' => $reply_to->getChangesetID(),
      'isNewFile' => (bool)$reply_to->getIsNewFile(),
      'lineNumber' => (int)$reply_to->getLineNumber(),
      'lineLength' => (int)$reply_to->getLineLength(),
    );
  }

  /**
   * Read the file and lines a new (non-reply) comment goes on.
   */
  private function readLocation(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    array $value) {
    $path = idx($value, 'path');
    if ($path === null) {
      throw new Exception(
        pht('Inline comment must have a "path".'));
    }
    if (!is_string($path) || !strlen($path)) {
      throw new Exception(
        pht('Inline comment "path" must be a nonempty string.'));
    }

    $diff = $this->loadDiff($viewer, $revision, idx($value, 'diff'));
    $changeset = $this->findChangeset($diff, $path);
    if (!$changeset) {
      throw new Exception(
        pht(
          'Inline comment "path" ("%s") is not a file changed by diff %s.',
          $path,
          $diff->getID()));
    }

    $line = self::readPositiveInt(idx($value, 'line'));
    if ($line === null) {
      throw new Exception(
        pht('Inline comment must have a "line".'));
    }
    if ($line === false) {
      throw new Exception(
        pht('Inline comment "line" must be a positive integer.'));
    }

    $length = self::readPositiveInt(idx($value, 'length', 1));
    if (!is_int($length)) {
      throw new Exception(
        pht('Inline comment "length" must be a positive integer.'));
    }

    $is_new = $this->readBool(idx($value, 'isNewFile', true));
    if ($is_new === null) {
      throw new Exception(
        pht('Inline comment "isNewFile" must be a boolean.'));
    }

    return array(
      'changesetID' => $changeset->getID(),
      'isNewFile' => $is_new,
      'lineNumber' => $line,
      // Storage counts the lines after the first, like "transaction.search"
      // reports "length" as this value plus one.
      'lineLength' => $length - 1,
    );
  }

  public function generateTransactions(
    PhabricatorApplicationTransaction $template,
    array $spec) {

    $field = $this->getEditField();
    $viewer = $field->getViewer();
    $revision = $field->getObject();

    $inline = $spec['value'];

    // Like the web UI, the author's own inlines start out as "Done".
    if ($viewer->getPHID() == $revision->getAuthorPHID()) {
      $inline->setFixedState(PhabricatorInlineComment::STATE_DONE);
    }

    $xaction = $this->newTransaction($template)
      ->attachComment($inline->getStorageObject());

    return array($xaction);
  }

  private function loadDiff(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    $diff_ref) {

    $use_active = ($diff_ref === null);
    if ($use_active) {
      $diff_ref = $revision->getActiveDiffPHID();
    } else if (!is_string($diff_ref) || ctype_digit($diff_ref)) {
      $diff_ref = self::readPositiveInt($diff_ref);
    }

    if (!$use_active && !$diff_ref) {
      throw new Exception(
        pht('Inline comment "diff" must be a diff ID or PHID.'));
    }

    // An edit type can build many inlines in a single request.
    $scope = $viewer->getPHID().':'.$revision->getPHID();
    if (isset($this->diffCache[$scope][$diff_ref])) {
      return $this->diffCache[$scope][$diff_ref];
    }

    $query = id(new DifferentialDiffQuery())
      ->setViewer($viewer)
      ->withRevisionIDs(array($revision->getID()))
      ->needChangesets(true);

    if (is_int($diff_ref)) {
      $query->withIDs(array($diff_ref));
    } else {
      $query->withPHIDs(array($diff_ref));
    }

    $diff = $query->executeOne();
    if (!$diff) {
      if ($use_active) {
        throw new Exception(
          pht('Unable to load the active diff for this revision.'));
      }

      throw new Exception(
        pht(
          'Inline comment "diff" ("%s") is not a diff of this revision.',
          $diff_ref));
    }

    $this->diffCache[$scope][$diff->getID()] = $diff;
    $this->diffCache[$scope][$diff->getPHID()] = $diff;
    return $diff;
  }

  private function findChangeset(DifferentialDiff $diff, $path) {
    $key = $diff->getID();
    if (!isset($this->changesetMaps[$key])) {
      // Prefer exact filenames to display names. mpull() keeps the last
      // match, so reverse the list to preserve the first match for each.
      $changesets = array_reverse($diff->getChangesets());
      $this->changesetMaps[$key] =
        mpull($changesets, null, 'getFilename') +
        mpull($changesets, null, 'getDisplayFilename');
    }

    return idx($this->changesetMaps[$key], $path);
  }

  /**
   * Accept form-encoded integers without truncation or overflow.
   * Keep omitted values distinct from invalid ones.
   */
  public static function readPositiveInt($value) {
    if ($value === null) {
      return null;
    }

    if (is_string($value) && ctype_digit($value)) {
      $digits = ltrim($value, '0');
      if ((string)(int)$digits !== $digits) {
        return false;
      }
      $value = (int)$digits;
    }

    return (is_int($value) && $value > 0) ? $value : false;
  }

  /**
   * Read a boolean, also accepting the strings sent by form-encoded Conduit
   * calls. Returns null for anything else.
   */
  private function readBool($value) {
    if (is_bool($value)) {
      return $value;
    }

    $map = array(
      'true' => true,
      '1' => true,
      'false' => false,
      '0' => false,
    );

    if (is_string($value) && isset($map[$value])) {
      return $map[$value];
    }

    return null;
  }

}
