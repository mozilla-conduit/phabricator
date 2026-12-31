<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class ReviewHelperHoldWorkerTestCase
  extends ReviewHelperDraftHoldFixtureTestCase {

  public function testTimeoutPublishesRevisionWaitingForReview() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    $this->runSweep();
    $revision = $this->reloadRevision($revision);

    $this->assertPublished(
      $revision,
      pht(
        'A revision Review Helper never reviewed should publish on '.
        'timeout.'));
    $this->assertEqual(
      ReviewHelperReleaseHoldTransaction::REASON_TIMEOUT,
      $this->loadReleaseReason($revision),
      pht('The hold should record that it was released by the timeout.'));
    $this->assertTrue(
      in_array(
        ReviewHelperReleaseHoldTransaction::TRANSACTIONTYPE,
        $this->loadTransactionTypes($revision),
        true),
      pht('The timeline should record why the revision was published.'));
  }

  public function testTimeoutStoryNamesTheRevisionAuthor() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $author = $this->generateNewTestUser();
    $revision = $this->holdRevision($this->newDraftRevision($author));

    $this->runSweep();

    $release = id(new DifferentialTransactionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withObjectPHIDs(array($revision->getPHID()))
      ->withTransactionTypes(
        array(ReviewHelperReleaseHoldTransaction::TRANSACTIONTYPE))
      ->needHandles(true)
      ->executeOne();

    $this->assertTrue(
      strpos($release->getTitleForTextMail(), $author->getUsername()) !== false,
      pht(
        'The timeout story should say whose behalf Review Helper published '.
        'the revision on.'));
  }

  public function testSweepLeavesRevisionThatIsNotOverdue() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    $this->runSweep();

    $this->assertHeldInDraft(
      $this->reloadRevision($revision),
      pht(
        'The sweep should not publish a revision held for less than the '.
        'timeout.'));
  }

  public function testSweepPublishesRevisionCreatedBeforeTheTimeout() {
    $env = $this->configureHold();
    $now = PhabricatorTime::getNow();
    $revision = $this->newDraftRevision($this->generateNewTestUser())
      ->setDateCreated($now - 3000);
    $revision->setProperty(
      ReviewHelperDraftHold::PROPERTY_HOLD,
      array(
        'status' => ReviewHelperDraftHold::STATUS_REVIEWING,
        'heldAt' => $now - 2000,
      ));
    $revision->save();

    $this->runSweep();

    $this->assertPublished(
      $this->reloadRevision($revision),
      pht(
        'The sweep should publish a revision held for longer than the '.
        'timeout.'));
  }

  public function testEnsureTriggerCreatesOneTrigger() {
    ReviewHelperHoldSweepWorker::ensureTrigger();
    ReviewHelperHoldSweepWorker::ensureTrigger();

    $triggers = id(new PhabricatorWorkerTriggerQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs(array(ReviewHelperHoldSweepWorker::TRIGGER_PHID))
      ->execute();

    $this->assertEqual(
      1,
      count($triggers),
      pht('Repeated calls to `ensureTrigger` should leave a single trigger.'));
  }

  public function testTimeoutPublishesEvenWhenTheHoldIsDisabled() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    $env->overrideEnvConfig('reviewhelper.draft-hold.enabled', false);
    $this->runSweep();

    $this->assertPublished(
      $this->reloadRevision($revision),
      pht(
        'Turning the hold off should never strand a revision that was '.
        'already held.'));
  }

  public function testTimeoutLeavesRevisionWithFindingsForTheAuthor() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));
    ReviewHelperDraftHold::recordFindings($revision);
    $revision->save();

    $this->runSweep();

    $this->assertHeldInDraft(
      $this->reloadRevision($revision),
      pht(
        'Once Review Helper has posted findings, the timeout should leave the '.
        'revision for the author to publish.'));
  }

  public function testTimeoutReleaseLeavesFindingsPostedDuringTheSweep() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));
    ReviewHelperDraftHold::recordFindings($revision);
    $revision->save();

    // Like a sweep that found the revision overdue just before Review Helper
    // posted its findings.
    ReviewHelperDraftHold::publishHeldRevision(
      $this->reloadRevision($revision),
      ReviewHelperReleaseHoldTransaction::REASON_TIMEOUT);

    $this->assertHeldInDraft(
      $this->reloadRevision($revision),
      pht(
        'A timeout release should not publish a revision whose findings were '.
        'posted after the sweep checked it.'));
  }

  public function testTimeoutIgnoresRevisionPublishedByTheAuthor() {
    $env = $this->configureHold(
      array('reviewhelper.draft-hold.timeout' => 0));
    $author = $this->generateNewTestUser();
    $revision = $this->holdRevision($this->newDraftRevision($author));

    $this->applyRevisionTransactions(
      $author,
      $revision,
      array(
        id(new DifferentialTransaction())
          ->setTransactionType(
            DifferentialRevisionRequestReviewTransaction::TRANSACTIONTYPE)
          ->setNewValue(true),
      ));
    $this->runSweep();

    $this->assertFalse(
      in_array(
        ReviewHelperReleaseHoldTransaction::TRANSACTIONTYPE,
        $this->loadTransactionTypes($this->reloadRevision($revision)),
        true),
      pht(
        'The timeout should not add a story to a revision the author already '.
        'published.'));
  }

  public function testSweepIsNotRetried() {
    $this->assertEqual(
      0,
      id(new ReviewHelperHoldSweepWorker(array()))->getMaximumRetryCount(),
      pht(
        'A failed sweep should not be retried, since the trigger queues a new '.
        'one every minute.'));
  }

  public function testFailedRequestPublishesRevision() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    id(new ReviewHelperHoldRequestWorker(
      array('revisionPHID' => $revision->getPHID())))
      ->executeTask();
    $revision = $this->reloadRevision($revision);

    $this->assertPublished(
      $revision,
      pht(
        'A revision should publish right away when Review Helper cannot be '.
        'reached, rather than waiting for the timeout.'));
    $this->assertEqual(
      ReviewHelperReleaseHoldTransaction::REASON_SERVICE_ERROR,
      $this->loadReleaseReason($revision),
      pht('The hold should record that Review Helper failed.'));
  }

  public function testRevisionMadePrivateAfterTheHoldIsNotSent() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));
    $revision->setViewPolicy(PhabricatorPolicies::POLICY_NOONE)->save();

    id(new ReviewHelperHoldRequestWorker(
      array('revisionPHID' => $revision->getPHID())))
      ->executeTask();
    $revision = $this->reloadRevision($revision);

    $this->assertPublished(
      $revision,
      pht(
        'A held revision made private should be published rather than sent '.
        'to Review Helper.'));

    $release = id(new DifferentialTransactionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withObjectPHIDs(array($revision->getPHID()))
      ->withTransactionTypes(
        array(ReviewHelperReleaseHoldTransaction::TRANSACTIONTYPE))
      ->executeOne();
    $this->assertEqual(
      pht('The revision is no longer eligible for AI review.'),
      $release->getMetadataValue(
        ReviewHelperReleaseHoldTransaction::METADATA_ERROR),
      pht(
        'The release should say the revision is no longer eligible, not that '.
        'the request failed.'));
  }

  public function testFailedReviewPublishesRevision() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    ReviewHelperHoldRequestWorker::handleResponse(
      $revision,
      array('status' => 'failed', 'message' => pht('The review failed.')));
    $revision = $this->reloadRevision($revision);

    $this->assertPublished(
      $revision,
      pht(
        'A revision should publish right away when Review Helper says its '.
        'review failed, since it will never post.'));
    $this->assertEqual(
      ReviewHelperReleaseHoldTransaction::REASON_SERVICE_ERROR,
      $this->loadReleaseReason($revision),
      pht('The hold should record that Review Helper failed.'));
  }

  public function testAlreadyPostedReviewPublishesRevision() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    ReviewHelperHoldRequestWorker::handleResponse(
      $revision,
      array('status' => 'published', 'message' => pht('Already reviewed.')));
    $revision = $this->reloadRevision($revision);

    $this->assertPublished(
      $revision,
      pht(
        'A revision should publish right away when Review Helper already '.
        'posted its review, since it won\'t post again.'));
    $this->assertEqual(
      ReviewHelperReleaseHoldTransaction::REASON_ALREADY_REVIEWED,
      $this->loadReleaseReason($revision),
      pht('The hold should record that Review Helper already reviewed it.'));
  }

  public function testReviewUnderWayKeepsTheHold() {
    $env = $this->configureHold();
    $revision = $this->holdRevision(
      $this->newDraftRevision($this->generateNewTestUser()));

    ReviewHelperHoldRequestWorker::handleResponse(
      $revision,
      array('status' => 'queued', 'message' => pht('Queued.')));

    $this->assertTrue(
      ReviewHelperDraftHold::isWaitingForReview(
        $this->reloadRevision($revision)),
      pht(
        'A revision should stay held while Review Helper\'s review is under '.
        'way.'));
  }

  private function runSweep(): void {
    id(new ReviewHelperHoldSweepWorker(array()))->executeTask();
  }

}
