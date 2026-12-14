<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavAnalyzeDiffWorkerTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testQueueingDuringGETRequest() {
    // A diff without an analysis.
    $diff_id = 54321;

    // In tests, connecting opens a transaction, which counts as a write.
    // Connect for the reads first, as a real request would be able to.
    CodeNavAnalysisStorage::loadSummaries(array($diff_id));
    PhabricatorCaches::getMutableStructureCache()->getKeys(array('x'));

    // Tests allow writes without a guard. Turn that off and install a guard
    // like the one for a GET request, whose CSRF check fails.
    $allow = new ReflectionProperty(
      'AphrontWriteGuard',
      'allowUnguardedWrites');
    $allow->setAccessible(true);
    $was_allowed = $allow->getValue();
    $allow->setValue(null, false);

    $guard = new AphrontWriteGuard(array($this, 'failCSRFCheck'));
    $caught = null;
    try {
      CodeNavAnalyzeDiffWorker::queueIfMissing($diff_id);
    } catch (Exception $ex) {
      $caught = $ex;
    }
    $guard->dispose();
    $allow->setValue(null, $was_allowed);

    $this->assertEqual(null, $caught);

    $tasks = id(new PhabricatorWorkerActiveTask())->loadAllWhere(
      'taskClass = %s',
      'CodeNavAnalyzeDiffWorker');
    $this->assertEqual(1, count($tasks));
  }

  public function failCSRFCheck() {
    throw new Exception(pht('Write during a GET request.'));
  }
}
