<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Builds real revisions in storage for testing the AI review draft hold, on
 * top of the automatic request fixture's revisions and repository.
 */
abstract class ReviewHelperDraftHoldFixtureTestCase
  extends ReviewHelperAutoRequestFixtureTestCase {

  const BOT_USERNAME = 'reviewhelperbot';

  /**
   * Configures a working hold for `getRepository`, with `$overrides` applied
   * on top. Callers must hold the returned scope until the test returns.
   */
  protected function configureHold(
    array $overrides = array()): PhabricatorScopedEnv {

    return self::beginHoldEnv($this->getRepository()->getPHID(), $overrides);
  }

  /**
   * Configures a working hold for `$repository_phid`, with `$overrides`
   * applied on top. Tests that don't need storage use this too, so the two
   * configs can't drift. Callers must hold the returned scope until the test
   * returns.
   */
  public static function beginHoldEnv(
    string $repository_phid,
    array $overrides = array()): PhabricatorScopedEnv {

    $config = $overrides + array(
      'reviewhelper.draft-hold.enabled' => true,
      'reviewhelper.draft-hold.pilot-phids' => array(),
      'reviewhelper.draft-hold.repository-phids' => array($repository_phid),
      'reviewhelper.draft-hold.timeout' => 1200,
      // Nothing listens here, so any request to Review Helper fails.
      'reviewhelper.url' => 'https://reviewhelper.invalid',
      'reviewhelper.timeout' => 5,
      'reviewhelper.bot-username' => self::BOT_USERNAME,
      'reviewhelper.repository-phids' => array(),
      'reviewhelper.allow-private-revisions' => false,
    );

    $env = PhabricatorEnv::beginScopedEnv();
    foreach ($config as $key => $value) {
      $env->overrideEnvConfig($key, $value);
    }

    return $env;
  }

  protected function newBotUser(): PhabricatorUser {
    $user = id(new PhabricatorUser())
      ->setRealName(pht('Review Helper'))
      ->setUserName(self::BOT_USERNAME)
      ->setIsApproved(1);

    $email = id(new PhabricatorUserEmail())
      ->setAddress('reviewhelperbot@example.com')
      ->setIsVerified(1);

    id(new PhabricatorUserEditor())
      ->setActor($user)
      ->createNewUser($user, $email);

    return $user;
  }

  /**
   * Creates a project whose only member is `$member`.
   */
  protected function newProjectWithMember(
    PhabricatorUser $member): PhabricatorProject {

    $project = PhabricatorProject::initializeNewProject($member);
    $xactions = array(
      id(new PhabricatorProjectTransaction())
        ->setTransactionType(PhabricatorProjectNameTransaction::TRANSACTIONTYPE)
        ->setNewValue(pht('AI Review Pilot %s', $this->getNextObjectSeed())),
      id(new PhabricatorProjectTransaction())
        ->setTransactionType(PhabricatorTransactions::TYPE_EDGE)
        ->setMetadataValue(
          'edge:type',
          PhabricatorProjectProjectHasMemberEdgeType::EDGECONST)
        ->setNewValue(
          array('=' => array($member->getPHID() => $member->getPHID()))),
    );

    id(new PhabricatorProjectTransactionEditor())
      ->setActor($member)
      ->setContentSource($this->newContentSource())
      ->setContinueOnNoEffect(true)
      ->applyTransactions($project, $xactions);

    return $project;
  }

  /**
   * Creates a user in the `secure-revision` project, which may act on other
   * users' drafts the way phab-bot and sheriffs do.
   */
  protected function newSecureRevisionMember(): PhabricatorUser {
    $user = $this->generateNewTestUser();

    $xactions = array(
      id(new PhabricatorProjectTransaction())
        ->setTransactionType(PhabricatorProjectNameTransaction::TRANSACTIONTYPE)
        ->setNewValue('secure-revision'),
      id(new PhabricatorProjectTransaction())
        ->setTransactionType(PhabricatorTransactions::TYPE_EDGE)
        ->setMetadataValue(
          'edge:type',
          PhabricatorProjectProjectHasMemberEdgeType::EDGECONST)
        ->setNewValue(
          array('=' => array($user->getPHID() => $user->getPHID()))),
    );

    id(new PhabricatorProjectTransactionEditor())
      ->setActor($user)
      ->setContentSource($this->newContentSource())
      ->setContinueOnNoEffect(true)
      ->applyTransactions(
        PhabricatorProject::initializeNewProject($user),
        $xactions);

    return $user;
  }

  /**
   * Holds a revision directly, skipping the `submit-draft` transaction.
   */
  protected function holdRevision(
    DifferentialRevision $revision): DifferentialRevision {

    ReviewHelperDraftHold::startHold($revision);
    $revision->save();

    return $this->reloadRevision($revision);
  }

  protected function loadTransactionTypes(
    DifferentialRevision $revision): array {

    $xactions = id(new DifferentialTransactionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withObjectPHIDs(array($revision->getPHID()))
      ->execute();

    return array_values(mpull($xactions, 'getTransactionType'));
  }

  protected function loadReleaseReason(
    DifferentialRevision $revision): ?string {

    $hold = $revision->getProperty(ReviewHelperDraftHold::PROPERTY_HOLD);
    return idx($hold, 'reason');
  }

  protected function assertPublished(
    DifferentialRevision $revision,
    string $message): void {

    $this->assertTrue(
      $revision->isNeedsReview() && $revision->getShouldBroadcast(),
      $message);
  }

  protected function assertHeldInDraft(
    DifferentialRevision $revision,
    string $message): void {

    $this->assertTrue(
      $revision->isDraft() && !$revision->getShouldBroadcast(),
      $message);
  }

}
