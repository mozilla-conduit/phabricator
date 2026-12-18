<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class DifferentialBugzillaBugIDValidatorTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testVisibleBugIsAskedOnce() {
    $user = $this->newBugzillaUser('101');

    $this->assertEqual(array(), $this->validate('1', $user));
    $this->assertEqual(array(), $this->validate('1', $user));
    $this->assertEqual(
      array(array('1', '101')),
      DifferentialBugzillaBugIDTestValidator::takeRequests(),
      pht('BMO should be asked once about a bug that the user can see.'));

    DifferentialBugzillaBugIDValidator::forgetVisibleBug();
    $this->validate('1', $user);
    $this->assertEqual(
      array(array('1', '101')),
      DifferentialBugzillaBugIDTestValidator::takeRequests(),
      pht('BMO should be asked again about a bug that was forgotten.'));
  }

  public function testOtherUserOrBugIsAskedAgain() {
    $user = $this->newBugzillaUser('101');
    $other = $this->newBugzillaUser('102');

    $this->validate('1', $user);
    $this->validate('1', $other);
    $this->validate('2', $other);
    $this->validate('1', $other);
    $this->assertEqual(
      array(
        array('1', '101'),
        array('1', '102'),
        array('2', '102'),
        array('1', '102'),
      ),
      DifferentialBugzillaBugIDTestValidator::takeRequests(),
      pht('BMO should be asked about another user and about another bug.'));
  }

  public function testOtherAnswerIsAskedAgain() {
    $user = $this->newBugzillaUser('101');

    $responses = array(
      'a bug that the user cannot see' => array(200, '{"result": "0"}'),
      'an error' => array(500, ''),
      'a bug that is not found' => array(404, ''),
      'a response that is not complete' => array(102, ''),
      'a redirect' => array(302, ''),
    );
    foreach ($responses as $label => $response) {
      list($status_code, $body) = $response;
      DifferentialBugzillaBugIDTestValidator::setResponse($status_code, $body);

      $this->assertEqual(1, count($this->validate('1', $user)), $label);
      $this->assertEqual(1, count($this->validate('1', $user)), $label);
      $this->assertEqual(
        array(array('1', '101'), array('1', '101')),
        DifferentialBugzillaBugIDTestValidator::takeRequests(),
        pht('BMO should be asked again after %s.', $label));
    }
  }

  public function testVisibleBugIsAskedAgainAfterAMinute() {
    $user = $this->newBugzillaUser('101');
    $now = PhabricatorTime::getNow();

    $this->validate('1', $user);

    $time = PhabricatorTime::pushTime($now + 59, 'UTC');
    $this->validate('1', $user);
    unset($time);
    $this->assertEqual(
      1,
      count(DifferentialBugzillaBugIDTestValidator::takeRequests()),
      pht('BMO should not be asked again within a minute.'));

    $time = PhabricatorTime::pushTime($now + 61, 'UTC');
    $this->validate('1', $user);
    unset($time);
    $this->assertEqual(
      1,
      count(DifferentialBugzillaBugIDTestValidator::takeRequests()),
      pht('BMO should be asked again after a minute.'));
  }

  protected function willRunOneTest($test) {
    parent::willRunOneTest($test);

    DifferentialBugzillaBugIDValidator::forgetVisibleBug();
    DifferentialBugzillaBugIDTestValidator::setResponse(200, '{"result": "1"}');
    DifferentialBugzillaBugIDTestValidator::takeRequests();
  }

  private function validate($bug_id, PhabricatorUser $user) {
    return DifferentialBugzillaBugIDTestValidator::validate(
      $bug_id,
      $user->getPHID());
  }

  private function newBugzillaUser($bmo_id) {
    $user = $this->generateNewTestUser();

    $config = id(new PhabricatorAuthProviderConfig())->loadOneWhere(
      'providerClass = %s',
      'PhabricatorBMOAuthProvider');
    if (!$config) {
      $config = id(new PhabricatorBMOAuthProvider())
        ->getDefaultProviderConfig()
        ->setProviderType('bmo')
        ->setProviderDomain('self')
        ->save();
    }

    $account = id(new PhabricatorExternalAccount())
      ->setProviderConfigPHID($config->getPHID())
      ->setUserPHID($user->getPHID())
      ->setAccountType('bmo')
      ->setAccountDomain('self')
      ->setAccountID('')
      ->save();

    id(new PhabricatorExternalAccountIdentifier())
      ->setProviderConfigPHID($config->getPHID())
      ->setExternalAccountPHID($account->getPHID())
      ->setIdentifierRaw($bmo_id)
      ->save();

    return $user;
  }

}
