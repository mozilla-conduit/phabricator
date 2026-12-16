<?php

final class PhabricatorUserSystemAgentTransactionTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testAdminCanMarkUserAsBot() {
    $admin = $this->generateNewTestAdmin();
    $user = $this->generateNewTestUser();

    $this->applySystemAgentTransaction($admin, $user, true);
    $this->assertTrue(
      (bool)$this->reloadUser($user)->getIsSystemAgent(),
      pht('An admin should be able to mark a user as a bot.'));

    $this->applySystemAgentTransaction($admin, $user, false);
    $this->assertFalse(
      (bool)$this->reloadUser($user)->getIsSystemAgent(),
      pht('An admin should be able to mark a bot as not a bot.'));
  }

  public function testMarkingUserAsBotTerminatesSessions() {
    $admin = $this->generateNewTestAdmin();
    $user = $this->generateNewTestUser();

    id(new PhabricatorAuthSessionEngine())->establishSession(
      PhabricatorAuthSession::TYPE_WEB,
      $user->getPHID(),
      false);
    $this->assertEqual(
      1,
      count($this->loadSessions($user)),
      pht('The user should have a web session before being marked as a bot.'));

    $this->applySystemAgentTransaction($admin, $user, true);
    $this->assertEqual(
      0,
      count($this->loadSessions($user)),
      pht('Marking a user as a bot should terminate their sessions.'));
  }

  public function testNonAdminCanNotMarkUserAsBot() {
    $actor = $this->generateNewTestUser();
    $user = $this->generateNewTestUser();

    $this->assertValidationFails($actor, $user, true);
    $this->assertFalse(
      (bool)$this->reloadUser($user)->getIsSystemAgent(),
      pht('A non-admin should not be able to mark a user as a bot.'));
  }

  public function testAdminCanNotMarkSelfAsBot() {
    $admin = $this->generateNewTestAdmin();

    $this->assertValidationFails($admin, $admin, true);
    $this->assertFalse(
      (bool)$this->reloadUser($admin)->getIsSystemAgent(),
      pht('An admin should not be able to mark their own account as a bot.'));
  }

  public function testAdminCanNotBeMarkedAsBot() {
    $admin = $this->generateNewTestAdmin();
    $other_admin = $this->generateNewTestAdmin();

    $this->assertValidationFails($admin, $other_admin, true);
    $this->assertFalse(
      (bool)$this->reloadUser($other_admin)->getIsSystemAgent(),
      pht('An administrator should not be able to be marked as a bot.'));
  }

  public function testMailingListCanNotBeMarkedAsBot() {
    $admin = $this->generateNewTestAdmin();
    $list = $this->generateNewTestUser();

    id(new PhabricatorUserEditor())
      ->setActor($admin)
      ->makeMailingListUser($list, true);

    $this->assertValidationFails($admin, $list, true);
    $this->assertFalse(
      (bool)$this->reloadUser($list)->getIsSystemAgent(),
      pht('A mailing list should not be able to be marked as a bot.'));
  }

  private function generateNewTestAdmin() {
    $admin = $this->generateNewTestUser();
    $admin->setIsAdmin(true)->save();

    return $admin;
  }

  private function applySystemAgentTransaction(
    PhabricatorUser $actor,
    PhabricatorUser $user,
    $is_bot) {

    $xactions = array();
    $xactions[] = id(new PhabricatorUserTransaction())
      ->setTransactionType(
        PhabricatorUserSystemAgentTransaction::TRANSACTIONTYPE)
      ->setNewValue($is_bot);

    // The transaction tries MFA, which needs a request, a cancel URI and a
    // session. A session already in high security skips the MFA prompt.
    $high_security_until =
      PhabricatorTime::getNow() + phutil_units('1 hour in seconds');
    $session = id(new PhabricatorAuthSession())
      ->setHighSecurityUntil($high_security_until);
    $actor->attachSession($session);

    $request = id(new AphrontRequest('example.com', '/'))
      ->setUser($actor);

    id(new PhabricatorUserTransactionEditor())
      ->setActor($actor)
      ->setContentSource($this->newContentSource())
      ->setRequest($request)
      ->setCancelURI('/')
      ->setContinueOnMissingFields(true)
      ->applyTransactions($user, $xactions);
  }

  private function assertValidationFails(
    PhabricatorUser $actor,
    PhabricatorUser $user,
    $is_bot) {

    $caught = null;
    try {
      $this->applySystemAgentTransaction($actor, $user, $is_bot);
    } catch (PhabricatorApplicationTransactionValidationException $ex) {
      $caught = $ex;
    }

    $this->assertTrue(
      ($caught instanceof PhabricatorApplicationTransactionValidationException),
      pht('Applying the `user.bot` transaction should fail validation.'));
  }

  private function loadSessions(PhabricatorUser $user) {
    return id(new PhabricatorAuthSessionQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withIdentityPHIDs(array($user->getPHID()))
      ->execute();
  }

  private function reloadUser(PhabricatorUser $user) {
    return id(new PhabricatorPeopleQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs(array($user->getPHID()))
      ->executeOne();
  }

}
