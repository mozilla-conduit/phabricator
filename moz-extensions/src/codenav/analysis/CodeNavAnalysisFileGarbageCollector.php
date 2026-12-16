<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Deletes analysis files that no diff property names any more (see
 * @{class:CodeNavAnalysisStorage}): those of destroyed diffs, whose
 * properties core deletes, and those left behind by a write that failed
 * halfway.
 */
final class CodeNavAnalysisFileGarbageCollector
  extends PhabricatorGarbageCollector {

  const COLLECTORCONST = 'codenav.analysis-files';

  const FILES_PER_STEP = 100;

  // A write uploads its files before it names them, so files younger than
  // this may be about to be named.
  const MIN_AGE = 86400;

  // Where this cycle of collection is. Each cycle walks through all
  // analysis files.
  private $cursor = 0;

  public function getCollectorName() {
    return pht('Code Navigation Analysis Files');
  }

  public function hasAutomaticPolicy() {
    return true;
  }

  protected function collectGarbage() {
    $files = id(new PhabricatorFile())->loadAllWhere(
      'authorPHID = %s AND id > %d ORDER BY id ASC LIMIT %d',
      CodeNavAnalysisStorage::getFileAuthorPHID(),
      $this->cursor,
      self::FILES_PER_STEP);
    if (!$files) {
      $this->cursor = 0;
      return false;
    }
    $this->cursor = (int)last($files)->getID();

    $diff_ids = array();
    foreach ($files as $file) {
      $parts = CodeNavAnalysisStorage::parseFileName($file->getName());
      if ($parts) {
        $diff_ids[] = $parts[0];
      }
    }
    $named = array();
    if ($diff_ids) {
      $properties = id(new DifferentialDiffProperty())->loadAllWhere(
        'diffID IN (%Ld) AND name LIKE %>',
        array_unique($diff_ids),
        CodeNavAnalysisStorage::FILE_PREFIX);
      foreach ($properties as $property) {
        foreach ((array)$property->getData() as $pointer) {
          $phid = idx((array)$pointer, 'filePHID');
          if (is_string($phid)) {
            $named[$phid] = true;
          }
        }
      }
    }

    $epoch = PhabricatorTime::getNow() - self::MIN_AGE;
    $garbage = array();
    foreach ($files as $file) {
      if (!isset($named[$file->getPHID()]) &&
          $file->getDateCreated() < $epoch) {
        $garbage[] = $file;
      }
    }
    CodeNavAnalysisStorage::deleteFiles($garbage);

    return (count($files) == self::FILES_PER_STEP);
  }
}
