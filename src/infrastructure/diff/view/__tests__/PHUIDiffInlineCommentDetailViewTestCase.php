<?php

final class PHUIDiffInlineCommentDetailViewTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testIsAuthorBot() {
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

    $human_inline = id(new DifferentialInlineComment())
      ->setAuthorPHID($human->getPHID());
    $this->assertFalse(
      $this->newDetailView($human_inline, $handles)->isAuthorBot(),
      pht('An inline written by a normal user should not be a bot inline.'));

    $bot_inline = id(new DifferentialInlineComment())
      ->setAuthorPHID($bot->getPHID());
    $this->assertTrue(
      $this->newDetailView($bot_inline, $handles)->isAuthorBot(),
      pht('An inline written by a bot user should be a bot inline.'));

    $synthetic_inline = id(new DifferentialInlineComment())
      ->setAuthorPHID($bot->getPHID())
      ->setSyntheticAuthor(pht('Lint'));
    $this->assertFalse(
      $this->newDetailView($synthetic_inline, $handles)->isAuthorBot(),
      pht('A synthetic inline, such as a lint message, should not be a '.
          'bot inline.'));
  }

  private function newDetailView(
    PhabricatorInlineComment $inline,
    array $handles) {

    return id(new PHUIDiffInlineCommentDetailView())
      ->setInlineComment($inline)
      ->setHandles($handles);
  }

}
