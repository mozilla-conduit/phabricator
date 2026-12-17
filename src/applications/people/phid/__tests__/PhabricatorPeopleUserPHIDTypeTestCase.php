<?php

final class PhabricatorPeopleUserPHIDTypeTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testUserHandleIsBot() {
    $viewer = $this->generateNewTestUser();
    $human = $this->generateNewTestUser();
    $bot = $this->generateNewTestUser();

    id(new PhabricatorUserEditor())
      ->setActor($viewer)
      ->makeSystemAgentUser($bot, true);

    $handles = id(new PhabricatorHandleQuery())
      ->setViewer($viewer)
      ->withPHIDs(array($human->getPHID(), $bot->getPHID()))
      ->execute();

    $this->assertFalse(
      $handles[$human->getPHID()]->getIsBot(),
      pht('A normal user\'s handle should not be marked as a bot.'));

    $this->assertTrue(
      $handles[$bot->getPHID()]->getIsBot(),
      pht('A bot user\'s handle should be marked as a bot.'));
  }

}
