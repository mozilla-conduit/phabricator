<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class ReviewHelperRequestReviewHeraldActionTestCase
  extends ReviewHelperAutoRequestFixtureTestCase {

  public function testDraftRevisionIsNotRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));

    $revision = $this->newDraftRevision($this->generateNewTestUser());

    $this->assertEqual(
      array(),
      $this->loadQueuedTaskClasses($revision),
      pht('A draft revision should not be sent to Review Helper.'));
  }

  public function testPublishingRequestsOneReview() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->newDraftRevision($author);

    $this->publish($author, $revision);

    $this->assertEqual(
      array('ReviewHelperAutoRequestWorker'),
      $this->loadQueuedTaskClasses($revision),
      pht('Publishing a revision should queue an AI review request.'));

    $this->applyRevisionTransactions(
      $author,
      $this->reloadRevision($revision),
      array(
        id(new DifferentialTransaction())
          ->setTransactionType(
            DifferentialRevisionTitleTransaction::TRANSACTIONTYPE)
          ->setNewValue(pht('Bug 1 - Retitled revision')),
      ));

    $this->assertEqual(
      array('ReviewHelperAutoRequestWorker'),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'Later edits should not queue another request from a rule that '.
        'applies only the first time.'));
  }

  public function testRevisionInOtherRepositoryIsNotRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->newRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->newDraftRevision($author);

    $this->publish($author, $revision);

    $this->assertEqual(
      array(),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'A revision in a repository the rule does not select should not be '.
        'sent to Review Helper.'));
  }

  public function testPrivateRevisionIsNotRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->makePrivate($this->newDraftRevision($author));

    $this->publish($author, $revision);

    $this->assertEqual(
      array(),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'A private revision should never be sent to Review Helper, even '.
        'when a rule matches it.'));
  }

  public function testReleasingAHoldDoesNotRequestAgain() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $revision = $this->newHeldRevision($this->generateNewTestUser());

    ReviewHelperDraftHold::publishHeldRevision(
      $revision,
      ReviewHelperReleaseHoldTransaction::REASON_TIMEOUT);

    $this->assertEqual(
      array(),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'Releasing a hold should not request a second review, since the hold '.
        'already requested one.'));
  }

  public function testReleasingAHoldWithANewDiffIsRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->newHeldRevision($author);

    $this->applyRevisionTransactions(
      $author,
      $revision,
      array(
        $this->newUpdateTransaction($author, $this->getRepository()),
        ReviewHelperReleaseHoldTransaction::newTransaction(
          ReviewHelperReleaseHoldTransaction::REASON_AUTHOR_UPDATED),
      ));

    $this->assertEqual(
      array('ReviewHelperAutoRequestWorker'),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'A release that comes with a new diff should request a review, since '.
        'the hold\'s review never saw that diff.'));
  }

  public function testPublishingAHeldRevisionEarlyDoesNotRequestAgain() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->newHeldRevision($author);

    $this->publish($author, $revision);

    $this->assertEqual(
      array(),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'Publishing a held revision before the review finishes should not '.
        'request a second review, since the hold already requested one.'));
  }

  public function testUpdateWithRequestReviewAfterFindingsIsRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(array($this->getRepository()));
    $author = $this->generateNewTestUser();
    $revision = $this->newHeldRevision($author);
    ReviewHelperDraftHold::recordFindings($revision);
    $revision->save();

    // `moz-phab` sends "Request Review" along with the new diff.
    $this->applyRevisionTransactions(
      $author,
      $this->reloadRevision($revision),
      array(
        $this->newUpdateTransaction($author, $this->getRepository()),
        id(new DifferentialTransaction())
          ->setTransactionType(
            DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE)
          ->setNewValue(true),
      ));

    $this->assertEqual(
      array('ReviewHelperAutoRequestWorker'),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'Updating the diff after findings should request a review of the new '.
        'diff, even when the update also requests review.'));
  }

  public function testEditAfterTheHoldEndsIsRequested() {
    $env = $this->configureReviewHelper();
    $this->newRequestReviewRule(
      array($this->getRepository()),
      HeraldRule::REPEAT_EVERY);
    $author = $this->generateNewTestUser();
    $revision = $this->newHeldRevision($author);
    ReviewHelperDraftHold::publishHeldRevision(
      $revision,
      ReviewHelperReleaseHoldTransaction::REASON_SERVICE_ERROR,
      pht('Review Helper is down.'));

    $this->applyRevisionTransactions(
      $author,
      $this->reloadRevision($revision),
      array($this->newUpdateTransaction($author, $this->getRepository())));

    $this->assertEqual(
      array('ReviewHelperAutoRequestWorker'),
      $this->loadQueuedTaskClasses($revision),
      pht(
        'A revision that was once held should still be reviewed by a rule '.
        'that applies to later edits.'));
  }

  public function testPersonalRulesCannotUseTheAction() {
    $action = new ReviewHelperRequestReviewHeraldAction();

    $this->assertFalse(
      $action->supportsRuleType(HeraldRuleTypeConfig::RULE_TYPE_PERSONAL),
      pht(
        'Personal rules should not be able to send other people\'s '.
        'revisions to Review Helper.'));
    $this->assertTrue(
      $action->supportsRuleType(HeraldRuleTypeConfig::RULE_TYPE_GLOBAL),
      pht('Global rules should be able to request AI reviews.'));
  }

  /**
   * Creates a global rule that requests an AI review for revisions in any of
   * `$repositories`, applying as often as `$repetition` allows.
   */
  private function newRequestReviewRule(
    array $repositories,
    string $repetition = HeraldRule::REPEAT_FIRST): HeraldRule {

    $rule = id(new HeraldRule())
      ->setName(pht('Request AI review'))
      ->setAuthorPHID($this->generateNewTestUser()->getPHID())
      ->setContentType(
        id(new HeraldDifferentialRevisionAdapter())->getAdapterContentType())
      ->setMustMatchAll(1)
      ->setRepetitionPolicyStringConstant($repetition)
      ->setRuleType(HeraldRuleTypeConfig::RULE_TYPE_GLOBAL)
      ->save();

    $rule->saveConditions(
      array(
        id(new HeraldCondition())
          ->setFieldName(DifferentialRevisionRepositoryHeraldField::FIELDCONST)
          ->setFieldCondition(HeraldAdapter::CONDITION_IS_ANY)
          ->setValue(mpull($repositories, 'getPHID')),
      ));

    $rule->saveActions(
      array(
        id(new HeraldActionRecord())
          ->setAction(ReviewHelperRequestReviewHeraldAction::ACTIONCONST)
          ->setTarget(null),
      ));

    return $rule;
  }

  private function newHeldRevision(
    PhabricatorUser $author): DifferentialRevision {

    $revision = $this->newDraftRevision($author);
    ReviewHelperDraftHold::startHold($revision);
    $revision->save();

    return $this->reloadRevision($revision);
  }

}
