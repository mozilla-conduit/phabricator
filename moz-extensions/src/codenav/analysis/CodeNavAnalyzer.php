<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Runs `codenav-analyzer` (moz-extensions/tools/codenav-analyzer), which
 * parses source files with tree-sitter and reports their definitions,
 * scopes and identifier occurrences.
 *
 * Only daemons run it, when a diff is uploaded. Web requests read what it
 * reported from storage (see @{class:CodeNavAnalysisStorage}).
 */
final class CodeNavAnalyzer extends Phobject {

  const TIMEOUT = 60;

  private $version;

  // Languages the analyzer supports, by file extension.
  private static $languages = array(
    'cpp' => array(
      'c', 'cc', 'cpp', 'cxx', 'c++', 'h', 'hh', 'hpp', 'hxx', 'h++', 'inl',
      'ipp', 'tcc', 'm', 'mm',
    ),
  );

  /**
   * The analyzer's language for a path, or null if it doesn't support it.
   */
  public static function getLanguageForPath($path) {
    $extension = phutil_utf8_strtolower(pathinfo($path, PATHINFO_EXTENSION));
    foreach (self::$languages as $language => $extensions) {
      if (in_array($extension, $extensions, true)) {
        return $language;
      }
    }
    return null;
  }

  /**
   * The version the analyzer reported in its last response.
   */
  public function getVersion() {
    return $this->version;
  }

  public static function getBinaryPath() {
    return PhabricatorEnv::getEnvConfig('codenav.analyzer-path');
  }

  /**
   * Analyze files.
   *
   * @param list<dict> $files Each with "id", "path", "language", "text" and
   *   optionally "complete" and "context" (see the analyzer's README).
   * @return map<string, dict> Results by file ID, without context files.
   */
  public function analyze(array $files) {
    if (!$files) {
      return array();
    }

    $request = phutil_json_encode(array('files' => array_values($files)));

    list($stdout) = id(new ExecFuture('%s analyze', self::getBinaryPath()))
      ->write($request)
      ->setTimeout(self::TIMEOUT)
      ->resolvex();

    $response = phutil_json_decode($stdout);
    $this->version = idx($response, 'version');
    $results = array();
    foreach (idx($response, 'files', array()) as $result) {
      if (!is_array($result) || !is_string(idx($result, 'id'))) {
        throw new Exception(pht('The analyzer returned a malformed result.'));
      }
      $results[$result['id']] = $result;
    }

    foreach ($files as $file) {
      if (!idx($file, 'context') && !isset($results[$file['id']])) {
        throw new Exception(
          pht('The analyzer returned no result for "%s".', $file['id']));
      }
    }

    return $results;
  }
}
