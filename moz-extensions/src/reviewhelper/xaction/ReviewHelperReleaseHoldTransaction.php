<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Publishes a revision that was held in draft for AI review, and records why.
 *
 * Phabricator applies this itself, so it isn't exposed through Conduit. If the
 * revision is no longer held (for example, the author already published it)
 * the transaction has no effect.
 */
final class ReviewHelperReleaseHoldTransaction
  extends DifferentialRevisionTransactionType {

  const TRANSACTIONTYPE = 'reviewhelper.hold.release';

  const REASON_NO_FINDINGS = 'no-findings';
  const REASON_AUTHOR_UPDATED = 'author-updated';
  const REASON_ALREADY_REVIEWED = 'already-reviewed';
  const REASON_SERVICE_ERROR = 'service-error';
  const REASON_TIMEOUT = 'timeout';

  const METADATA_ERROR = 'reviewhelper.error';

  public static function newTransaction(
    string $reason,
    ?string $error = null): DifferentialTransaction {

    $xaction = id(new DifferentialTransaction())
      ->setTransactionType(self::TRANSACTIONTYPE)
      ->setNewValue($reason);

    if ($error !== null) {
      $xaction->setMetadataValue(self::METADATA_ERROR, $error);
    }

    return $xaction;
  }

  public function generateOldValue($object) {
    return null;
  }

  public function generateNewValue($object, $value) {
    // Leave the old and new values equal so the transaction is dropped as
    // having no effect.
    if (!ReviewHelperDraftHold::isHeld($object)) {
      return null;
    }

    // The sweep checks for overdue revisions before it locks them, so Review
    // Helper may have posted findings since. Those wait on the author.
    $is_timeout = ($value === self::REASON_TIMEOUT);
    if ($is_timeout && !ReviewHelperDraftHold::isWaitingForReview($object)) {
      return null;
    }

    return $value;
  }

  public function applyInternalEffects($object, $value) {
    $object
      ->setModernRevisionStatus(DifferentialRevisionStatus::NEEDS_REVIEW)
      ->setShouldBroadcast(true);

    ReviewHelperDraftHold::releaseHold($object, $value);
  }

  public function getRequiredCapabilities(
    $object,
    PhabricatorApplicationTransaction $xaction) {

    // Review Helper's bot account releases the hold when it posts a review with
    // no findings, and it may not be able to edit the revision.
    return null;
  }

  public function getColor() {
    return 'sky';
  }

  public function getIcon() {
    return 'fa-magic';
  }

  public function getActionName() {
    return pht('Published');
  }

  public function getTitle() {
    switch ($this->getNewValue()) {
      case self::REASON_NO_FINDINGS:
        return pht(
          '%s published this revision for review on behalf of %s because '.
          'Review Helper found no issues.',
          $this->renderAuthor(),
          $this->renderRevisionAuthor());
      case self::REASON_AUTHOR_UPDATED:
        return pht(
          '%s published this revision for review by updating it after '.
          'Review Helper\'s review.',
          $this->renderAuthor());
      case self::REASON_ALREADY_REVIEWED:
        return pht(
          '%s published this revision for review on behalf of %s because '.
          'Review Helper had already reviewed it.',
          $this->renderAuthor(),
          $this->renderRevisionAuthor());
      case self::REASON_SERVICE_ERROR:
        return pht(
          '%s published this revision for review on behalf of %s because '.
          'Review Helper could not review it: %s',
          $this->renderAuthor(),
          $this->renderRevisionAuthor(),
          $this->getMetadataValue(self::METADATA_ERROR));
      case self::REASON_TIMEOUT:
        return pht(
          '%s published this revision for review on behalf of %s because '.
          'Review Helper did not finish reviewing it in time.',
          $this->renderAuthor(),
          $this->renderRevisionAuthor());
      default:
        return pht(
          '%s published this revision for review.',
          $this->renderAuthor());
    }
  }

  /**
   * Names the revision's author, since most releases are made for them by
   * Review Helper rather than by the author.
   */
  private function renderRevisionAuthor() {
    return $this->renderHandle($this->getObject()->getAuthorPHID());
  }

  public function getTitleForFeed() {
    return pht(
      '%s published %s for review.',
      $this->renderAuthor(),
      $this->renderObject());
  }

}
