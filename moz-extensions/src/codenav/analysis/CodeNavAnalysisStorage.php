<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Stores what the analysis of a diff found, as properties of the diff.
 *
 * Diffs never change, so neither does their analysis, and diff properties
 * are durable (unlike caches) and need no tables of their own:
 *
 *   - "codenav:summary": a @{class:CodeNavDiffSummary}, read for every diff
 *     in a stack;
 *   - "codenav:file:<changesetID>": where both sides'
 *     @{class:CodeNavFileAnalysis} are, read only for the changeset on
 *     screen.
 *
 * File analyses are the bulk of the data, so each side is a compressed
 * file of its own, which nobody can view, and a click decodes only its
 * side. Decoded sides are cached. Core loads all of a diff's properties
 * for every revision page and Conduit call, so they stay small.
 *
 * Anyone who can edit a revision can write its diffs' properties, so a
 * file is only read, or deleted, if this class wrote it for that side of
 * that diff (see @{method:isFileFor}).
 */
final class CodeNavAnalysisStorage extends Phobject {

  const SUMMARY = 'codenav:summary';
  const FILE_PREFIX = 'codenav:file:';

  const ENCODING = 'gzdeflate';

  // The largest compressed side whose decoded form is cached, about the
  // analysis of a 170 KB source file.
  const MAX_CACHED_BYTES = 131072;

  // The largest decoded side, several times the analysis of the largest
  // file analyzed (see @{class:CodeNavDiffAnalysisEngine}), so a corrupt
  // file can't inflate to more memory than a request has.
  const MAX_DECODED_BYTES = 8388608;

  /**
   * @param list<int> $diff_ids
   * @return map<int, CodeNavDiffSummary> Usable summaries by diff ID. Diffs
   *   without one, or with one from an older format, are left out.
   */
  public static function loadSummaries(array $diff_ids) {
    if (!$diff_ids) {
      return array();
    }

    $properties = id(new DifferentialDiffProperty())->loadAllWhere(
      'diffID IN (%Ld) AND name = %s',
      $diff_ids,
      self::SUMMARY);

    $summaries = array();
    foreach ($properties as $property) {
      $data = $property->getData();
      if (!is_array($data)) {
        continue;
      }
      $summary = CodeNavDiffSummary::newFromDictionary($data);
      if ($summary) {
        $summaries[(int)$property->getDiffID()] = $summary;
      }
    }
    return $summaries;
  }

  /**
   * One side of a changeset's analysis.
   *
   * @param string $side "old" or "new".
   * @return CodeNavFileAnalysis|null
   */
  public static function loadFileAnalysis($diff_id, $changeset_id, $side) {
    $property = id(new DifferentialDiffProperty())->loadOneWhere(
      'diffID = %d AND name = %s',
      $diff_id,
      self::FILE_PREFIX.$changeset_id);
    if (!$property) {
      return null;
    }

    $phid = self::getFilePHID($property, $side);
    if ($phid === null) {
      return null;
    }

    // A file is never changed: writing an analysis writes new files. The
    // key names what the file was checked to be. The cache is APCu, which
    // Phabricator's own caches share and which is small, so big files
    // aren't cached.
    $cache = PhabricatorCaches::getRuntimeCache();
    $key = implode(':', array('codenav.file', $phid, $diff_id,
      $changeset_id, $side));
    $data = $cache->getKey($key);
    if (!is_array($data)) {
      $file = idx(self::loadFiles(array($phid)), $phid);
      if (!$file ||
          !self::isFileFor($file, $diff_id, $changeset_id, $side)) {
        return null;
      }
      $data = self::decompress($file);
      if (!is_array($data)) {
        return null;
      }
      if ($file->getByteSize() <= self::MAX_CACHED_BYTES) {
        $cache->setKey($key, $data, phutil_units('1 hour in seconds'));
      }
    }

    try {
      return CodeNavFileAnalysis::newFromDictionary($data);
    } catch (Exception $ex) {
      // An older format, ignored until the diff is analyzed again.
      return null;
    }
  }

  /**
   * Which of some changesets of a diff were analyzed, by one query.
   *
   * @param list<int> $changeset_ids
   * @return map<int, bool> Analyzed changeset IDs.
   */
  public static function loadAnalyzedChangesetIDs(
    $diff_id,
    array $changeset_ids
  ) {
    if (!$changeset_ids) {
      return array();
    }
    $names = array();
    foreach ($changeset_ids as $changeset_id) {
      $names[] = self::FILE_PREFIX.(int)$changeset_id;
    }
    $properties = id(new DifferentialDiffProperty())->loadAllWhere(
      'diffID = %d AND name IN (%Ls)',
      $diff_id,
      $names);

    $out = array();
    foreach ($properties as $property) {
      $changeset_id = (int)substr(
        $property->getName(),
        strlen(self::FILE_PREFIX));
      $out[$changeset_id] = true;
    }
    return $out;
  }

  /**
   * Every analyzed changeset of a diff.
   *
   * @return map<int, map<string, CodeNavFileAnalysis>> Sides by changeset ID.
   */
  public static function loadAllFileAnalyses($diff_id) {
    $files = self::loadFilesForDiffs(array($diff_id));

    $analyses = array();
    foreach ($files as $file) {
      list(, $changeset_id, $side) = self::parseFileName($file->getName());
      $data = self::decompress($file);
      if (!is_array($data)) {
        continue;
      }
      try {
        $analyses[$changeset_id][$side] =
          CodeNavFileAnalysis::newFromDictionary($data);
      } catch (Exception $ex) {
        // An older format.
      }
    }
    return $analyses;
  }

  /**
   * Replace a diff's stored analysis.
   *
   * @param map<int, map<string, CodeNavFileAnalysis>> $files Sides by
   *   changeset ID.
   */
  public static function write(
    DifferentialDiff $diff,
    CodeNavDiffSummary $summary,
    array $files
  ) {
    $diff_id = (int)$diff->getID();
    $old_files = self::loadFilesForDiffs(array($diff_id));

    // Files are written first, and deleted again if anything fails, so
    // that the properties never name a file that isn't there.
    $new_files = array();
    $pointers = array();
    $table = new DifferentialDiffProperty();
    $in_transaction = false;
    try {
      foreach ($files as $changeset_id => $sides) {
        $pointers[$changeset_id] = array();
        foreach ($sides as $side => $analysis) {
          $file = self::newFile(
            $diff_id,
            $changeset_id,
            $side,
            $analysis->toDictionary());
          if ($file) {
            $new_files[] = $file;
            $pointers[$changeset_id][$side] = array(
              'encoding' => self::ENCODING,
              'filePHID' => $file->getPHID(),
            );
          }
        }
      }

      $table->openTransaction();
      $in_transaction = true;
      self::deleteProperties(array($diff_id));
      foreach ($pointers as $changeset_id => $data) {
        id(new DifferentialDiffProperty())
          ->setDiffID($diff_id)
          ->setName(self::FILE_PREFIX.$changeset_id)
          ->setData($data)
          ->save();
      }

      // The summary goes last: its presence means the analysis is complete.
      id(new DifferentialDiffProperty())
        ->setDiffID($diff_id)
        ->setName(self::SUMMARY)
        ->setData($summary->toDictionary())
        ->save();
      $table->saveTransaction();
      $in_transaction = false;
    } catch (Exception $ex) {
      if ($in_transaction) {
        $table->killTransaction();
      }
      self::deleteFiles($new_files);
      throw $ex;
    }

    self::deleteFiles($old_files);
  }

  /**
   * Delete what is stored about diffs. Viewing one of them analyzes it
   * again (see @{method:CodeNavAnalyzeDiffWorker::queueIfMissing}).
   *
   * @param list<int> $diff_ids
   */
  public static function deleteForDiffs(array $diff_ids) {
    if (!$diff_ids) {
      return;
    }
    $files = self::loadFilesForDiffs($diff_ids);
    self::deleteProperties($diff_ids);
    self::deleteFiles($files);
  }

  /**
   * The author of every file this class writes. Nobody else can write a
   * file with this author.
   */
  public static function getFileAuthorPHID() {
    return PhabricatorApplication::getByClass('PhabricatorCodeNavApplication')
      ->getPHID();
  }

  public static function getFileName($diff_id, $changeset_id, $side) {
    return sprintf(
      'codenav-diff%d-changeset%d-%s.json.z',
      $diff_id,
      $changeset_id,
      $side);
  }

  /**
   * @return list<int|string>|null Diff ID, changeset ID and side.
   */
  public static function parseFileName($name) {
    $matches = null;
    if (!preg_match(
      '/^codenav-diff(\d+)-changeset(\d+)-(old|new)\.json\.z\z/',
      $name,
      $matches)) {
      return null;
    }
    return array((int)$matches[1], (int)$matches[2], $matches[3]);
  }

  /**
   * Whether a file is the analysis of a side of a changeset of a diff,
   * written by this class. A property may name any file.
   */
  public static function isFileFor(
    PhabricatorFile $file,
    $diff_id,
    $changeset_id,
    $side
  ) {
    return ($file->getAuthorPHID() === self::getFileAuthorPHID()) &&
      ($file->getName() === self::getFileName($diff_id, $changeset_id, $side));
  }

  /**
   * @return list<PhabricatorFile>
   */
  public static function loadFiles(array $phids) {
    if (!$phids) {
      return array();
    }
    $files = id(new PhabricatorFileQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withPHIDs($phids)
      ->execute();
    return mpull($files, null, 'getPHID');
  }

  /**
   * @return list<PhabricatorFile> The files the properties of diffs name,
   *   which are their analyses.
   */
  private static function loadFilesForDiffs(array $diff_ids) {
    $properties = id(new DifferentialDiffProperty())->loadAllWhere(
      'diffID IN (%Ld) AND name LIKE %>',
      $diff_ids,
      self::FILE_PREFIX);

    $wanted = array();
    foreach ($properties as $property) {
      foreach (array('old', 'new') as $side) {
        $phid = self::getFilePHID($property, $side);
        if ($phid !== null) {
          $wanted[$phid] = array(
            (int)$property->getDiffID(),
            (int)substr($property->getName(), strlen(self::FILE_PREFIX)),
            $side,
          );
        }
      }
    }

    $files = array();
    foreach (self::loadFiles(array_keys($wanted)) as $phid => $file) {
      list($diff_id, $changeset_id, $side) = $wanted[$phid];
      if (self::isFileFor($file, $diff_id, $changeset_id, $side)) {
        $files[] = $file;
      }
    }
    return $files;
  }

  private static function getFilePHID(
    DifferentialDiffProperty $property,
    $side
  ) {
    $pointer = idx((array)$property->getData(), $side);
    if (!is_array($pointer) || idx($pointer, 'encoding') !== self::ENCODING) {
      return null;
    }
    $phid = idx($pointer, 'filePHID');
    return is_string($phid) ? $phid : null;
  }

  private static function deleteProperties(array $diff_ids) {
    $table = new DifferentialDiffProperty();
    queryfx(
      $table->establishConnection('w'),
      'DELETE FROM %R WHERE diffID IN (%Ld) AND (name = %s OR name LIKE %>)',
      $table,
      $diff_ids,
      self::SUMMARY,
      self::FILE_PREFIX);
  }

  public static function deleteFiles(array $files) {
    foreach ($files as $file) {
      try {
        $file->delete();
      } catch (Exception $ex) {
        // The garbage collector deletes it later.
        phlog($ex);
      }
    }
  }

  /**
   * @return PhabricatorFile|null Null if the data is too big to be read
   *   back.
   */
  private static function newFile(
    $diff_id,
    $changeset_id,
    $side,
    array $data
  ) {
    $json = phutil_json_encode($data);
    if (strlen($json) > self::MAX_DECODED_BYTES) {
      return null;
    }

    // Large files are stored in chunks if a storage engine can.
    return id(new PhabricatorIteratorFileUploadSource())
      ->setName(self::getFileName($diff_id, $changeset_id, $side))
      ->setViewPolicy(PhabricatorPolicies::POLICY_NOONE)
      ->setMIMEType('application/octet-stream')
      ->setAuthorPHID(self::getFileAuthorPHID())
      ->setIterator(new ArrayIterator(array(gzdeflate($json, 6))))
      ->uploadFile();
  }

  private static function decompress(PhabricatorFile $file) {
    try {
      $raw = $file->loadFileData();
    } catch (Exception $ex) {
      phlog($ex);
      return null;
    }
    // Gives up soon after the output passes the limit, which it checks
    // only roughly.
    $json = @gzinflate($raw, self::MAX_DECODED_BYTES);
    if ($json === false || strlen($json) > self::MAX_DECODED_BYTES) {
      return null;
    }
    try {
      return phutil_json_decode($json);
    } catch (PhutilJSONParserException $ex) {
      return null;
    }
  }
}
