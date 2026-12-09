<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Tracks revisions held in draft while Review Helper reviews them.
 *
 * A new revision in an allow-listed repository stays in draft until the author
 * publishes it, Review Helper finds nothing, or the review fails or times out.
 * The hold always fails open: anything unexpected publishes the revision.
 *
 * The hold state is stored as a revision property, and a revision is only held
 * while it is also still an unbroadcast draft, so publishing it by any route
 * (including "Request Review") ends the hold.
 */
final class ReviewHelperDraftHold extends Phobject {

  const PROPERTY_HOLD = 'reviewhelper.draft-hold';

  // Set on "Request Review" transactions that end a hold, with the reason.
  const METADATA_PUBLISH_REASON = 'reviewhelper.hold.release';

  // Waiting for Review Helper to post its review.
  const STATUS_REVIEWING = 'reviewing';
  // Review Helper posted findings, and the author has not responded yet.
  const STATUS_FINDINGS = 'findings';
  // The hold ended and the revision was published.
  const STATUS_RELEASED = 'released';

  // phab-bot submits new revisions within seconds of their creation, so an
  // older revision is never held. This keeps every hold within the sweep's
  // reach (see `ReviewHelperHoldSweepWorker`).
  const MAXIMUM_REVISION_AGE = 86400; // 1 day

/* -(  Eligibility  )-------------------------------------------------------- */

  /**
   * Whether a new revision should be held in draft for AI review.
   *
   * Call this after the revision's view policy has been set, since private
   * revisions are never held.
   */
  public static function shouldHoldRevision(
    DifferentialRevision $revision): bool {

    if (!self::isConfigured()) {
      return false;
    }

    if (!$revision->isDraft() || $revision->getShouldBroadcast()) {
      return false;
    }

    if ($revision->getHoldAsDraft()) {
      return false;
    }

    $age = PhabricatorTime::getNow() - $revision->getDateCreated();
    if ($age > self::MAXIMUM_REVISION_AGE) {
      return false;
    }

    $allowed_phids = PhabricatorEnv::getEnvConfig(
      'reviewhelper.draft-hold.repository-phids');
    if (!$allowed_phids) {
      return false;
    }

    if (!in_array($revision->getRepositoryPHID(), $allowed_phids, true)) {
      return false;
    }

    if (!self::isPublic($revision)) {
      return false;
    }

    if (!ReviewHelperService::isEligibleForReview($revision)) {
      return false;
    }

    return self::isAuthorInPilot($revision);
  }

  /**
   * Whether the revision's author is in the pilot, when
   * `reviewhelper.draft-hold.pilot-phids` limits the hold to those users and
   * the members of those projects.
   */
  private static function isAuthorInPilot(
    DifferentialRevision $revision): bool {

    $pilot_phids = PhabricatorEnv::getEnvConfig(
      'reviewhelper.draft-hold.pilot-phids');
    if (!$pilot_phids) {
      return true;
    }

    $author_phid = $revision->getAuthorPHID();
    if (in_array($author_phid, $pilot_phids, true)) {
      return true;
    }

    $project_type = PhabricatorProjectProjectPHIDType::TYPECONST;
    $project_phids = array();
    foreach ($pilot_phids as $phid) {
      if (phid_get_type($phid) === $project_type) {
        $project_phids[] = $phid;
      }
    }
    if (!$project_phids) {
      return false;
    }

    $projects = id(new PhabricatorProjectQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs($project_phids)
      ->withMemberPHIDs(array($author_phid))
      ->setLimit(1)
      ->execute();

    return (bool)$projects;
  }

  /**
   * Secure revisions are never held, even when
   * `reviewhelper.allow-private-revisions` lets Review Helper review them.
   */
  private static function isPublic(DifferentialRevision $revision): bool {
    $public_policies = array(
      PhabricatorPolicies::POLICY_PUBLIC,
      PhabricatorPolicies::POLICY_USER,
    );

    return in_array($revision->getViewPolicy(), $public_policies, true);
  }

  /**
   * Whether a held revision may still be sent to Review Helper, since its
   * view policy or tags may have changed after it was held.
   */
  public static function canRequestReview(
    DifferentialRevision $revision): bool {

    if (!self::isPublic($revision)) {
      return false;
    }

    if (self::isSecureAfterEdit($revision, array())) {
      return false;
    }

    return ReviewHelperService::isEligibleForReview($revision);
  }

  /**
   * Whether the revision will still be tagged `#secure-revision` once an
   * edit's `$xactions` are saved. Secure revisions are never held. Tag changes
   * are saved after the rest of the edit, so this reads them from the edit.
   */
  public static function isSecureAfterEdit(
    DifferentialRevision $revision,
    array $xactions): bool {

    $secure_project = id(new PhabricatorProjectQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withNames(array('secure-revision'))
      ->executeOne();
    if (!$secure_project) {
      return false;
    }

    $edge_type = PhabricatorProjectObjectHasProjectEdgeType::EDGECONST;
    $tag_phids = null;
    foreach ($xactions as $xaction) {
      $is_tag_edit =
        $xaction->getTransactionType() === PhabricatorTransactions::TYPE_EDGE &&
        $xaction->getMetadataValue('edge:type') == $edge_type;
      if ($is_tag_edit) {
        $tag_phids = array_keys($xaction->getNewValue());
      }
    }

    if ($tag_phids === null) {
      $tag_phids = PhabricatorEdgeQuery::loadDestinationPHIDs(
        $revision->getPHID(),
        $edge_type);
    }

    return in_array($secure_project->getPHID(), $tag_phids, true);
  }

  /**
   * Whether the hold is switched on and Review Helper is set up well enough to
   * release it. Without a bot username Phabricator can't tell when Review
   * Helper has finished, so every held revision would wait for the timeout.
   */
  public static function isConfigured(): bool {
    if (!PhabricatorEnv::getEnvConfig('reviewhelper.draft-hold.enabled')) {
      return false;
    }

    if (!PhabricatorEnv::getEnvConfig('reviewhelper.url')) {
      return false;
    }

    if (!PhabricatorEnv::getEnvConfig('reviewhelper.bot-username')) {
      return false;
    }

    return true;
  }

/* -(  Hold State  )--------------------------------------------------------- */

  /**
   * The hold's status, or `null` if the revision is not currently held.
   */
  public static function getHoldStatus(
    DifferentialRevision $revision): ?string {

    if (!$revision->isDraft() || $revision->getShouldBroadcast()) {
      return null;
    }

    $hold = $revision->getProperty(self::PROPERTY_HOLD);
    if (!is_array($hold)) {
      return null;
    }

    $status = idx($hold, 'status');
    $held_statuses = array(self::STATUS_REVIEWING, self::STATUS_FINDINGS);
    if (in_array($status, $held_statuses, true)) {
      return $status;
    }

    return null;
  }

  public static function isHeld(DifferentialRevision $revision): bool {
    return self::getHoldStatus($revision) !== null;
  }

  /**
   * Whether the revision was ever held, including holds that have ended.
   */
  public static function wasEverHeld(DifferentialRevision $revision): bool {
    return self::getHeldAt($revision) !== null;
  }

  /**
   * Whether an edit's transactions end a hold and publish the revision.
   */
  public static function releasesHold(array $xactions): bool {
    foreach ($xactions as $xaction) {
      $type = $xaction->getTransactionType();
      if ($type === ReviewHelperReleaseHoldTransaction::TRANSACTIONTYPE) {
        return true;
      }

      // A "Request Review" that ends the hold early (see
      // `annotateEarlyPublishes`).
      if ($xaction->getMetadataValue(self::METADATA_PUBLISH_REASON) !== null) {
        return true;
      }
    }

    return false;
  }

  public static function isWaitingForReview(
    DifferentialRevision $revision): bool {
    return self::getHoldStatus($revision) === self::STATUS_REVIEWING;
  }

  public static function hasFindings(DifferentialRevision $revision): bool {
    return self::getHoldStatus($revision) === self::STATUS_FINDINGS;
  }

  public static function getHeldAt(DifferentialRevision $revision): ?int {
    $hold = $revision->getProperty(self::PROPERTY_HOLD);
    if (!is_array($hold)) {
      return null;
    }

    return idx($hold, 'heldAt');
  }

  public static function startHold(DifferentialRevision $revision): void {
    $revision->setProperty(
      self::PROPERTY_HOLD,
      array(
        'status' => self::STATUS_REVIEWING,
        'heldAt' => PhabricatorTime::getNow(),
      ));
  }

  public static function recordFindings(DifferentialRevision $revision): void {
    self::updateHold($revision, array('status' => self::STATUS_FINDINGS));
  }

  public static function releaseHold(
    DifferentialRevision $revision,
    string $reason): void {

    self::updateHold(
      $revision,
      array(
        'status' => self::STATUS_RELEASED,
        'reason' => $reason,
        'releasedAt' => PhabricatorTime::getNow(),
      ));
  }

/* -(  Publishing Early  )--------------------------------------------------- */

  /**
   * The "Request Review" action's label while the revision is held, or `null`
   * to keep the usual label.
   */
  public static function getPublishActionLabel(
    DifferentialRevision $revision,
    bool $is_author): ?string {

    if (!self::isHeld($revision)) {
      return null;
    }

    if ($is_author) {
      return pht('Publish Without AI Review');
    }

    return pht('Begin Review Without AI Review');
  }

  /**
   * The "Request Review" action's description while the revision is held, or
   * `null` to keep the usual description.
   */
  public static function getPublishActionDescription(
    DifferentialRevision $revision): ?string {

    if (self::isWaitingForReview($revision)) {
      return pht(
        'Review Helper has not finished reviewing this revision. Reviewers '.
        'will be notified now, without waiting for its findings.');
    }

    if (self::hasFindings($revision)) {
      return pht(
        'Review Helper found issues that have not been addressed in a new '.
        'diff. Reviewers will be notified now, and can see the findings.');
    }

    return null;
  }

  /**
   * Notes on any "Request Review" in an edit why it ends the hold, before the
   * edit is applied and the revision stops being held. The reason is shown in
   * the timeline and recorded by `recordEarlyPublishes`.
   */
  public static function annotateEarlyPublishes(
    DifferentialRevision $revision,
    array $xactions): void {

    $reason = self::getEarlyPublishReason($revision, $xactions);
    if ($reason === null) {
      return;
    }

    $request_type =
      DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE;
    foreach ($xactions as $xaction) {
      if ($xaction->getTransactionType() === $request_type) {
        $xaction->setMetadataValue(self::METADATA_PUBLISH_REASON, $reason);
      }
    }
  }

  /**
   * Records in the hold state that an annotated "Request Review" published the
   * revision. The editor calls this once every transaction's internal effects
   * have been applied, before the revision is saved.
   */
  public static function recordEarlyPublishes(
    DifferentialRevision $revision,
    array $xactions): void {

    if (!$revision->getShouldBroadcast()) {
      return;
    }

    foreach ($xactions as $xaction) {
      $reason = $xaction->getMetadataValue(self::METADATA_PUBLISH_REASON);
      if ($reason !== null) {
        self::releaseHold($revision, $reason);
        return;
      }
    }
  }

  private static function getEarlyPublishReason(
    DifferentialRevision $revision,
    array $xactions): ?string {

    $types = mpull($xactions, 'getTransactionType');
    $requests_review = in_array(
      DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE,
      $types,
      true);
    if (!$requests_review) {
      return null;
    }

    if (self::isWaitingForReview($revision)) {
      return ReviewHelperReleaseHoldTransaction::REASON_SKIPPED_REVIEW;
    }

    if (!self::hasFindings($revision)) {
      return null;
    }

    // `moz-phab` requests review whenever it updates a draft, so an update
    // after the findings is the author responding, not skipping them.
    $updates_diff = in_array(
      DifferentialRevisionUpdateTransaction::TRANSACTIONTYPE,
      $types,
      true);
    if ($updates_diff) {
      return ReviewHelperReleaseHoldTransaction::REASON_AUTHOR_UPDATED;
    }

    return ReviewHelperReleaseHoldTransaction::REASON_SKIPPED_FINDINGS;
  }

/* -(  Responding to Edits  )------------------------------------------------ */

  /**
   * Builds the transactions that move a held revision along in response to an
   * edit, for the editor to add to that edit.
   *
   * When Review Helper posts its review, the revision is published if there
   * are no inline findings, and otherwise waits on the author. Once it is
   * waiting, the author updating the diff publishes it.
   */
  public static function newTransactionsForEdit(
    PhabricatorUser $actor,
    DifferentialRevision $revision,
    array $xactions): array {

    if (self::isWaitingForReview($revision) && self::isBotUser($actor)) {
      return self::newTransactionsForReview($xactions);
    }

    $is_author = ($actor->getPHID() === $revision->getAuthorPHID());
    if (self::hasFindings($revision) && $is_author) {
      return self::newTransactionsForAuthorEdit($xactions);
    }

    return array();
  }

  private static function newTransactionsForReview(array $xactions): array {
    $types = mpull($xactions, 'getTransactionType');

    $finding_count = count(
      array_keys($types, DifferentialTransaction::TYPE_INLINE));
    if ($finding_count) {
      return array(
        ReviewHelperFindingsTransaction::newTransaction($finding_count),
      );
    }

    if (in_array(PhabricatorTransactions::TYPE_COMMENT, $types, true)) {
      return array(
        ReviewHelperReleaseHoldTransaction::newTransaction(
          ReviewHelperReleaseHoldTransaction::REASON_NO_FINDINGS),
      );
    }

    return array();
  }

  private static function newTransactionsForAuthorEdit(array $xactions): array {
    $types = mpull($xactions, 'getTransactionType');

    // A "Request Review" in the same edit, which `moz-phab` sends when it
    // updates a draft, already publishes the revision.
    $requests_review = in_array(
      DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE,
      $types,
      true);
    $updates_diff = in_array(
      DifferentialRevisionUpdateTransaction::TRANSACTIONTYPE,
      $types,
      true);

    // An author who also plans changes or abandons the revision isn't ready
    // for review, and releasing the hold would override their choice.
    $status_types = array(
      DifferentialRevisionPlanChangesTransaction::TRANSACTIONTYPE,
      DifferentialRevisionAbandonTransaction::TRANSACTIONTYPE,
      DifferentialRevisionCloseTransaction::TRANSACTIONTYPE,
    );
    $changes_status = (bool)array_intersect($types, $status_types);

    if ($updates_diff && !$requests_review && !$changes_status) {
      return array(
        ReviewHelperReleaseHoldTransaction::newTransaction(
          ReviewHelperReleaseHoldTransaction::REASON_AUTHOR_UPDATED),
      );
    }

    return array();
  }

  private static function isBotUser(PhabricatorUser $user): bool {
    $bot_username = PhabricatorEnv::getEnvConfig('reviewhelper.bot-username');
    if (!$bot_username) {
      return false;
    }

    // The omnipotent user, which Review Helper publishes held revisions as,
    // has no username.
    $username = $user->getUsername();
    if ($username === null) {
      return false;
    }

    // Usernames are case-insensitive, like the config option's validation.
    return strcasecmp($username, $bot_username) === 0;
  }

/* -(  Publishing  )--------------------------------------------------------- */

  /**
   * Publishes a held revision on behalf of the Review Helper application. Has
   * no effect if the revision is no longer held.
   */
  public static function publishHeldRevision(
    DifferentialRevision $revision,
    string $reason,
    ?string $error = null): void {

    MozLogger::log(
      'Publishing revision held for AI review',
      'reviewhelper.draft-hold.publish',
      array('Fields' => array(
        'revision_id' => $revision->getID(),
        'reason' => $reason,
        'error' => $error,
      )));

    $xactions = array(
      ReviewHelperReleaseHoldTransaction::newTransaction($reason, $error),
    );

    $content_source = PhabricatorContentSource::newForSource(
      PhabricatorDaemonContentSource::SOURCECONST);

    id(new DifferentialTransactionEditor())
      ->setActor(PhabricatorUser::getOmnipotentUser())
      ->setActingAsPHID(id(new PhabricatorReviewHelperApplication())->getPHID())
      ->setContentSource($content_source)
      ->setContinueOnNoEffect(true)
      ->setContinueOnMissingFields(true)
      ->applyTransactions($revision, $xactions);
  }

  private static function updateHold(
    DifferentialRevision $revision,
    array $changes): void {

    $hold = $revision->getProperty(self::PROPERTY_HOLD);
    if (!is_array($hold)) {
      $hold = array();
    }

    $revision->setProperty(self::PROPERTY_HOLD, $changes + $hold);
  }

}
