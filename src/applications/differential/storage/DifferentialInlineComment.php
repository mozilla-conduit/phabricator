<?php

final class DifferentialInlineComment
  extends PhabricatorInlineComment {

  protected function newStorageObject() {
    return new DifferentialTransactionComment();
  }

  /**
   * Build the content of an inline comment from the "content" and
   * "suggestionText" values a Conduit caller sent.
   *
   * A null suggestion means the comment suggests no edit. An empty one
   * suggests deleting the commented lines.
   */
  public static function newContentStateFromConduit(
    $content,
    $suggestion_text) {

    if (!is_string($content)) {
      throw new Exception(
        pht('Inline comment "content" must be a string.'));
    }

    if ($suggestion_text !== null && !is_string($suggestion_text)) {
      throw new Exception(
        pht('Inline comment "suggestionText" must be a string.'));
    }

    // An empty suggestion is valid (it deletes the commented lines), but it
    // still needs "content": Phabricator treats an inline with no text and an
    // empty suggestion as empty, and drops it. This can be allowed once
    // https://bugzilla.mozilla.org/show_bug.cgi?id=2085149 is fixed.
    if (!strlen($content) && !strlen((string)$suggestion_text)) {
      throw new Exception(
        pht(
          'Inline comment must have a nonempty "content" or '.
          '"suggestionText".'));
    }

    // The suggestion replaces whole lines, and is rendered with the lines
    // after it appended directly, so it must end with a newline. The web UI
    // starts from the original lines, which already end with one.
    if (strlen((string)$suggestion_text) &&
        !preg_match('/\n\z/', $suggestion_text)) {
      $suggestion_text .= "\n";
    }

    $state = id(new PhabricatorDiffInlineCommentContentState())
      ->setContentText($content);
    if ($suggestion_text !== null) {
      $state
        ->setContentHasSuggestion(true)
        ->setContentSuggestionText($suggestion_text);
    }

    return $state;
  }

  public function getControllerURI() {
    return urisprintf(
      '/differential/comment/inline/edit/%s/',
      $this->getRevisionID());
  }

  public function getTransactionCommentForSave() {
    $content_source = PhabricatorContentSource::newForSource(
      PhabricatorOldWorldContentSource::SOURCECONST);

    $this->getStorageObject()
      ->setViewPolicy('public')
      ->setEditPolicy($this->getAuthorPHID())
      ->setContentSource($content_source)
      ->attachIsHidden(false)
      ->setCommentVersion(1);

    return $this->getStorageObject();
  }

  public function supportsHiding() {
    if ($this->getSyntheticAuthor()) {
      return false;
    }
    return true;
  }

  public function isHidden() {
    if (!$this->supportsHiding()) {
      return false;
    }
    return $this->getStorageObject()->getIsHidden();
  }

  public static function newFromModernComment(
    DifferentialTransactionComment $comment) {

    $obj = new DifferentialInlineComment();
    $obj->setStorageObject($comment);

    return $obj;
  }

  public function setChangesetID($id) {
    $this->getStorageObject()->setChangesetID($id);
    return $this;
  }

  public function getChangesetID() {
    return $this->getStorageObject()->getChangesetID();
  }

  public function setRevision(DifferentialRevision $revision) {
    $this->getStorageObject()->setRevisionPHID($revision->getPHID());
    return $this;
  }

  public function getRevisionPHID() {
    return $this->getStorageObject()->getRevisionPHID();
  }

  // Although these are purely transitional, they're also *extra* dumb.

  public function setRevisionID($revision_id) {
    $revision = id(new DifferentialRevision())->load($revision_id);
    return $this->setRevision($revision);
  }

  public function getRevisionID() {
    $phid = $this->getStorageObject()->getRevisionPHID();
    if (!$phid) {
      return null;
    }

    $revision = id(new DifferentialRevision())->loadOneWhere(
      'phid = %s',
      $phid);
    if (!$revision) {
      return null;
    }
    return $revision->getID();
  }

}
