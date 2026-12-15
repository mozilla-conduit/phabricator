<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavAnalysisStorageTestCase extends PhabricatorTestCase {

  protected function getPhabricatorTestCaseConfiguration() {
    return array(
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    );
  }

  public function testRoundTrip() {
    // Storage only needs the diff's ID.
    $diff = new DifferentialDiff();
    $diff->setID(12345);

    $new = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('x', 3, array(
          'role' => 'local',
          'declLine' => 1,
        )),
      ),
    ));
    $old = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
    ));
    $summary = id(new CodeNavDiffSummary())
      ->setFileInfo(7, array('path' => 'a.cpp', 'status' => 'ok'));

    CodeNavAnalysisStorage::write(
      $diff,
      $summary,
      array(7 => array('old' => $old, 'new' => $new)));

    $summaries = CodeNavAnalysisStorage::loadSummaries(array(12345));
    $this->assertEqual(
      'ok',
      idx($summaries[12345]->getFileInfo(7), 'status'));

    $loaded = CodeNavAnalysisStorage::loadFileAnalysis(12345, 7, 'new');
    $occurrence = $loaded->findOccurrence(3, 2, 'x');
    $this->assertEqual(1, $occurrence['declLine']);

    // Again, from the cache.
    $loaded = CodeNavAnalysisStorage::loadFileAnalysis(12345, 7, 'new');
    $this->assertEqual(1, count($loaded->getOccurrences()));

    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadFileAnalysis(12345, 7, 'old')
        ->getOccurrences());
    $this->assertEqual(
      null,
      CodeNavAnalysisStorage::loadFileAnalysis(12345, 8, 'new'));

    $this->assertEqual(
      array(7 => true),
      CodeNavAnalysisStorage::loadAnalyzedChangesetIDs(12345, array(7, 8)));
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadAnalyzedChangesetIDs(12346, array(7)));

    $all = CodeNavAnalysisStorage::loadAllFileAnalyses(12345);
    $this->assertEqual(array(7), array_keys($all));
    $sides = array_keys($all[7]);
    sort($sides);
    $this->assertEqual(array('new', 'old'), $sides);

    // Writing again replaces everything.
    CodeNavAnalysisStorage::write(
      $diff,
      CodeNavDiffSummary::newWithStatus(CodeNavDiffSummary::STATUS_FAILED),
      array());
    $this->assertEqual(
      null,
      CodeNavAnalysisStorage::loadFileAnalysis(12345, 7, 'new'));
    $summaries = CodeNavAnalysisStorage::loadSummaries(array(12345));
    $this->assertEqual(
      CodeNavDiffSummary::STATUS_FAILED,
      $summaries[12345]->getStatus());
  }

  public function testAnalysesAreFiles() {
    $diff = new DifferentialDiff();
    $diff->setID(12347);
    $this->writeAnalysis($diff);

    // Core loads all of a diff's properties for every revision page and
    // Conduit call, so the analysis isn't in them.
    $property = $this->loadFileProperty(12347, 7);
    $this->assertTrue(strlen(phutil_json_encode($property->getData())) < 200);

    $file = $this->loadFile(12347, 7, 'new');
    $this->assertEqual(
      PhabricatorPolicies::POLICY_NOONE,
      $file->getViewPolicy());
    $this->assertFalse(
      PhabricatorPolicyFilter::hasCapability(
        $this->generateNewTestUser(),
        $file,
        PhabricatorPolicyCapability::CAN_VIEW));

    // Writing again replaces the files, and deleting deletes them.
    $this->writeAnalysis($diff);
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadFiles(array($file->getPHID())));
    $file = $this->loadFile(12347, 7, 'new');
    CodeNavAnalysisStorage::deleteForDiffs(array(12347));
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadFiles(array($file->getPHID())));
  }

  public function testPropertiesOnlyNameTheirOwnFiles() {
    // Anyone who can edit a revision can write its diffs' properties, e.g.
    // to name another diff's analysis, or a file somebody uploaded.
    $other = new DifferentialDiff();
    $other->setID(12348);
    $this->writeAnalysis($other);
    $others = $this->loadFile(12348, 7, 'new');

    $user = $this->generateNewTestUser();
    $uploaded = PhabricatorFile::newFromFileData(
      gzdeflate(phutil_json_encode(CodeNavFileAnalysis::newFromAnalyzerResult(
        array('status' => 'ok'))->toDictionary())),
      array(
        'name' => CodeNavAnalysisStorage::getFileName(12349, 7, 'old'),
        'authorPHID' => $user->getPHID(),
      ));

    $this->newFileProperty(12349, 7, array(
      'new' => $others->getPHID(),
      'old' => $uploaded->getPHID(),
    ));

    foreach (array('old', 'new') as $side) {
      $this->assertEqual(
        null,
        CodeNavAnalysisStorage::loadFileAnalysis(12349, 7, $side));
    }
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadAllFileAnalyses(12349));

    // Nor are they deleted with the diff's analysis.
    CodeNavAnalysisStorage::deleteForDiffs(array(12349));
    $this->assertEqual(
      2,
      count(CodeNavAnalysisStorage::loadFiles(
        array($others->getPHID(), $uploaded->getPHID()))));
  }

  public function testOversizedDataIsRejected() {
    // A small stored file must not inflate past the limit. Without it, this
    // would load: whitespace after JSON is allowed.
    $analysis = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
    ));
    $json = phutil_json_encode($analysis->toDictionary());
    $padding = str_repeat(' ', 2 * CodeNavAnalysisStorage::MAX_DECODED_BYTES);
    $file = PhabricatorFile::newFromFileData(
      gzdeflate($json.$padding, 9),
      array(
        'name' => CodeNavAnalysisStorage::getFileName(12346, 7, 'new'),
        'authorPHID' => CodeNavAnalysisStorage::getFileAuthorPHID(),
      ));
    $this->newFileProperty(12346, 7, array('new' => $file->getPHID()));

    $this->assertEqual(
      null,
      CodeNavAnalysisStorage::loadFileAnalysis(12346, 7, 'new'));
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadAllFileAnalyses(12346));
  }

  public function testOrphanedFilesAreCollected() {
    $diff = new DifferentialDiff();
    $diff->setID(12350);
    $this->writeAnalysis($diff);
    $file = $this->loadFile(12350, 7, 'new');

    // Destroying a diff deletes its properties, but not its files.
    $this->loadFileProperty(12350, 7)->delete();

    $collector = new CodeNavAnalysisFileGarbageCollector();
    while ($collector->runCollector()) {
      // Walk through all files.
    }
    $this->assertEqual(
      1,
      count(CodeNavAnalysisStorage::loadFiles(array($file->getPHID()))),
      pht('A write may be about to name a new file.'));

    queryfx(
      $file->establishConnection('w'),
      'UPDATE %R SET dateCreated = %d WHERE id = %d',
      $file,
      PhabricatorTime::getNow() - phutil_units('2 days in seconds'),
      $file->getID());
    $collector = new CodeNavAnalysisFileGarbageCollector();
    while ($collector->runCollector()) {
      // Walk through all files.
    }
    $this->assertEqual(
      array(),
      CodeNavAnalysisStorage::loadFiles(array($file->getPHID())));
  }

  private function writeAnalysis(DifferentialDiff $diff) {
    $analysis = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        CodeNavDiffAnalysisEngineTestCase::newOccurrence('x', 3),
      ),
    ));
    CodeNavAnalysisStorage::write(
      $diff,
      new CodeNavDiffSummary(),
      array(7 => array('old' => $analysis, 'new' => $analysis)));
  }

  private function loadFileProperty($diff_id, $changeset_id) {
    return id(new DifferentialDiffProperty())->loadOneWhere(
      'diffID = %d AND name = %s',
      $diff_id,
      CodeNavAnalysisStorage::FILE_PREFIX.$changeset_id);
  }

  private function loadFile($diff_id, $changeset_id, $side) {
    $data = $this->loadFileProperty($diff_id, $changeset_id)->getData();
    $phid = $data[$side]['filePHID'];
    return idx(CodeNavAnalysisStorage::loadFiles(array($phid)), $phid);
  }

  private function newFileProperty($diff_id, $changeset_id, array $phids) {
    $data = array();
    foreach ($phids as $side => $phid) {
      $data[$side] = array(
        'encoding' => CodeNavAnalysisStorage::ENCODING,
        'filePHID' => $phid,
      );
    }
    id(new DifferentialDiffProperty())
      ->setDiffID($diff_id)
      ->setName(CodeNavAnalysisStorage::FILE_PREFIX.$changeset_id)
      ->setData($data)
      ->save();
  }
}
