<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class ReviewHelperDraftHoldPilotTestCase
  extends ReviewHelperDraftHoldFixtureTestCase {

  public function testEveryAuthorIsHeldWithAnEmptyPilot() {
    $env = $this->configureHold();
    $revision = $this->newDraftRevision($this->generateNewTestUser());

    $this->assertTrue(
      ReviewHelperDraftHold::shouldHoldRevision($revision),
      pht(
        'An empty `reviewhelper.draft-hold.pilot-phids` should hold every '.
        'author.'));
  }

  public function testUserInThePilotIsHeld() {
    $author = $this->generateNewTestUser();
    $env = $this->configurePilot(array($author->getPHID()));

    $this->assertTrue(
      ReviewHelperDraftHold::shouldHoldRevision(
        $this->newDraftRevision($author)),
      pht('A revision by a user listed in the pilot should be held.'));
  }

  public function testPilotProjectMemberIsHeld() {
    $author = $this->generateNewTestUser();
    $pilot = $this->newProjectWithMember($author);
    $env = $this->configurePilot(array($pilot->getPHID()));

    $this->assertTrue(
      ReviewHelperDraftHold::shouldHoldRevision(
        $this->newDraftRevision($author)),
      pht('A revision by a member of a project in the pilot should be held.'));
  }

  public function testAuthorOutsideThePilotIsNotHeld() {
    $pilot_member = $this->generateNewTestUser();
    $pilot = $this->newProjectWithMember($pilot_member);
    $env = $this->configurePilot(
      array($pilot->getPHID(), $pilot_member->getPHID()));

    $this->assertFalse(
      ReviewHelperDraftHold::shouldHoldRevision(
        $this->newDraftRevision($this->generateNewTestUser())),
      pht(
        'A revision by an author who is neither listed in the pilot nor a '.
        'member of a pilot project should not be held.'));
  }

  private function configurePilot(array $pilot_phids): PhabricatorScopedEnv {
    return $this->configureHold(
      array('reviewhelper.draft-hold.pilot-phids' => $pilot_phids));
  }

}
