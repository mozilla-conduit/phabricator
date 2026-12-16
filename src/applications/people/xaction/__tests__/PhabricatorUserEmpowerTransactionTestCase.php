<?php

final class PhabricatorUserEmpowerTransactionTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testBotCanNotBeMadeAdmin() {
    $admin = $this->generateNewTestUser();
    $admin->setIsAdmin(true)->save();

    $bot = $this->generateNewTestUser();
    id(new PhabricatorUserEditor())
      ->setActor($admin)
      ->makeSystemAgentUser($bot, true);

    $xactions = array();
    $xactions[] = id(new PhabricatorUserTransaction())
      ->setTransactionType(PhabricatorUserEmpowerTransaction::TRANSACTIONTYPE)
      ->setNewValue(true);

    $caught = null;
    try {
      id(new PhabricatorUserTransactionEditor())
        ->setActor($admin)
        ->setContentSource($this->newContentSource())
        ->setContinueOnMissingFields(true)
        ->applyTransactions($bot, $xactions);
    } catch (PhabricatorApplicationTransactionValidationException $ex) {
      $caught = $ex;
    }

    $this->assertTrue(
      ($caught instanceof PhabricatorApplicationTransactionValidationException),
      pht('Making a bot an administrator should fail validation.'));

    $reloaded = id(new PhabricatorPeopleQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs(array($bot->getPHID()))
      ->executeOne();
    $this->assertFalse(
      (bool)$reloaded->getIsAdmin(),
      pht('A bot should not be able to be made an administrator.'));
  }

}
