<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavAnalysisGarbageCollectorTestCase
  extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testCollection() {
    $user = $this->generateNewTestUser();
    $day = phutil_units('1 day in seconds');
    $now = PhabricatorTime::getNow();

    // A revision nobody touched for 40 days.
    $idle = $this->newRevision($user, $now - 40 * $day);
    $idle_diff = $this->newDiff($user, $idle, $now - 40 * $day);

    // An active revision, updated 40 days ago and again yesterday.
    $active = $this->newRevision($user, $now - $day);
    $replaced = $this->newDiff($user, $active, $now - 50 * $day);
    $replaced_recently = $this->newDiff($user, $active, $now - 40 * $day);
    $latest = $this->newDiff($user, $active, $now - $day);

    // Replaced 40 days ago, so long unused.
    $this->assertAnalyzed(true, $replaced);

    $collector = new CodeNavAnalysisGarbageCollector();
    while ($collector->runCollector()) {
      // Walk through all diffs.
    }

    $this->assertAnalyzed(false, $idle_diff);
    $this->assertAnalyzed(
      false,
      $replaced,
      pht('Replaced 40 days ago.'));
    $this->assertAnalyzed(
      true,
      $replaced_recently,
      pht('Replaced yesterday.'));
    $this->assertAnalyzed(true, $latest);
  }

  private function newRevision(PhabricatorUser $user, $modified) {
    $revision = DifferentialRevision::initializeNewRevision($user)
      ->setTitle(pht('Test'))
      ->setActiveDiffPHID('PHID-DIFF-test')
      ->setLineCount(1)
      ->save();
    $this->setDates(new DifferentialRevision(), $revision->getID(), $modified);
    return $revision;
  }

  private function newDiff(
    PhabricatorUser $user,
    DifferentialRevision $revision,
    $created
  ) {
    $diff = DifferentialDiff::initializeNewDiff($user)
      ->setRevisionID($revision->getID())
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->setCreationMethod('test')
      ->setLineCount(1)
      ->save();
    $this->setDates(new DifferentialDiff(), $diff->getID(), $created);

    $file = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
    ));
    CodeNavAnalysisStorage::write(
      $diff,
      new CodeNavDiffSummary(),
      array(1 => array('new' => $file)));
    return $diff;
  }

  private function setDates(LiskDAO $table, $id, $epoch) {
    queryfx(
      $table->establishConnection('w'),
      'UPDATE %R SET dateCreated = %d, dateModified = %d WHERE id = %d',
      $table,
      $epoch,
      $epoch,
      $id);
  }

  private function assertAnalyzed(
    $expected,
    DifferentialDiff $diff,
    $message = null
  ) {
    $summaries = CodeNavAnalysisStorage::loadSummaries(
      array($diff->getID()));
    $this->assertEqual(
      $expected,
      isset($summaries[$diff->getID()]),
      $message);
    if (!$expected) {
      $this->assertEqual(
        null,
        CodeNavAnalysisStorage::loadFileAnalysis(
          $diff->getID(),
          1,
          'new'));
    }
  }
}
