<?php

final class DifferentialRevisionQueryTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testExcludedAuthors() {
    $alice = $this->generateNewTestUser();
    $bob = $this->generateNewTestUser();

    $alice_revision = $this->generateNewTestRevision($alice);
    $bob_revision = $this->generateNewTestRevision(
      $bob,
      null,
      array(
        array(
          'type' => 'reviewers.add',
          'value' => array($alice->getPHID()),
        ),
      ));

    $this->assertEqual(
      array($bob_revision->getPHID()),
      $this->loadRevisionPHIDs(
        id(new DifferentialRevisionQuery())
          ->withExcludedAuthors(array($alice->getPHID()))));

    $both_phids = array($alice_revision->getPHID(), $bob_revision->getPHID());
    sort($both_phids);
    $this->assertEqual(
      $both_phids,
      $this->loadRevisionPHIDs(
        id(new DifferentialRevisionQuery())
          ->withResponsibleUsers(array($alice->getPHID()))));

    $this->assertEqual(
      array($bob_revision->getPHID()),
      $this->loadRevisionPHIDs(
        id(new DifferentialRevisionQuery())
          ->withResponsibleUsers(array($alice->getPHID()))
          ->withExcludedAuthors(array($alice->getPHID()))));
  }

  private function loadRevisionPHIDs(DifferentialRevisionQuery $query) {
    $revisions = $query
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->execute();

    $phids = mpull($revisions, 'getPHID');
    sort($phids);
    return array_values($phids);
  }

}
