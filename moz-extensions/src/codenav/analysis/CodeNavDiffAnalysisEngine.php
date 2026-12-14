<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Analyzes one diff: rebuilds the old and new text of its files, runs the
 * analyzer on them, and works out what the diff does to symbols.
 *
 * Runs in a daemon (see @{class:CodeNavAnalyzeDiffWorker}), never in a web
 * request.
 */
final class CodeNavDiffAnalysisEngine extends Phobject {

  // Kinds of symbols that contain others. Changes inside them are changes
  // of their members, not of them.
  private static $containerKinds = array(
    'class' => true,
    'struct' => true,
    'union' => true,
    'enum' => true,
    'namespace' => true,
  );

  // Limits, so a huge or generated diff can't tie up a daemon. The
  // analyzer's output is about ten times the size of its input, so files are
  // analyzed in batches, and each batch's output is compacted before the
  // next one runs.
  const MAX_FILE_BYTES = 1048576;
  const MAX_FILES = 400;
  const MAX_TOTAL_BYTES = 16777216;
  // PHP needs about 100 times a batch's size while it decodes the output.
  const MAX_BATCH_BYTES = 2097152;
  // Headers read for what they tell about classes, per batch.
  const MAX_CONTEXT_BYTES = 4194304;
  const GIT_TIMEOUT = 15;

  // Paths that are vendored or generated, where navigation isn't worth the
  // cost. Matched against the start of the path or any directory in it.
  private static $excludedDirectories = array(
    'third_party/',
    '__GENERATED__/',
  );

  private $diff;
  private $repository;
  private $analyzer;
  private $maxBatchBytes = self::MAX_BATCH_BYTES;
  // Why the last batch the analyzer failed on failed.
  private $lastAnalyzerError;

  public function __construct(
    DifferentialDiff $diff,
    ?PhabricatorRepository $repository
  ) {
    $this->diff = $diff;
    $this->repository = $repository;
    $this->analyzer = new CodeNavAnalyzer();
  }

  /**
   * For tests: analyze with something other than the real binary.
   */
  public function setAnalyzer($analyzer) {
    $this->analyzer = $analyzer;
    return $this;
  }

  /**
   * For tests: analyze in smaller batches.
   */
  public function setMaxBatchBytes($bytes) {
    $this->maxBatchBytes = $bytes;
    return $this;
  }

  /**
   * Analyze the diff and store the result.
   */
  public function analyzeAndStore() {
    $changesets = id(new DifferentialChangesetQuery())
      ->setViewer(PhabricatorUser::getOmnipotentUser())
      ->withDiffs(array($this->diff))
      ->needHunks(true)
      ->execute();

    list($summary, $files) = $this->analyze($changesets);
    CodeNavAnalysisStorage::write($this->diff, $summary, $files);
    return $summary;
  }

  /**
   * @param list<DifferentialChangeset> $changesets With hunks.
   * @return pair<CodeNavDiffSummary,
   *   map<int, map<string, CodeNavFileAnalysis>>>
   */
  public function analyze(array $changesets) {
    $summary = new CodeNavDiffSummary();

    // Pick the files to analyze. The limits are applied to the size of the
    // hunks first, so a huge diff doesn't read files from the repository
    // only to skip them.
    $estimates = array();
    $by_id = array();
    foreach ($changesets as $changeset) {
      $id = (int)$changeset->getID();
      $path = $changeset->getFilename();

      // Everything sent to the analyzer, or stored, is JSON, so it must be
      // valid UTF-8.
      if (!phutil_is_utf8($path)) {
        $summary->setFileInfo(
          $id,
          array(
            'path' => phutil_utf8ize($path),
            'status' => 'skipped',
            'reason' => 'not-utf8',
          ));
        continue;
      }
      $info = array('path' => $path);

      $language = CodeNavAnalyzer::getLanguageForPath($path);
      if ($language === null) {
        $summary->setFileInfo($id, $info + array('status' => 'unsupported'));
        continue;
      }
      if ($this->isExcluded($path)) {
        $summary->setFileInfo($id, $info + array('status' => 'excluded'));
        continue;
      }
      $file_type = (int)$changeset->getFileType();
      if ($file_type !== DifferentialChangeType::FILE_TEXT ||
          !$changeset->getHunks()) {
        $summary->setFileInfo($id, $info + array('status' => 'unsupported'));
        continue;
      }

      $estimate = 0;
      foreach ($changeset->getHunks() as $hunk) {
        $estimate += strlen($hunk->getChanges());
      }
      $estimates[$id] = $estimate;
      $by_id[$id] = array(
        'changeset' => $changeset,
        'language' => $language,
      );
    }

    // Keep the smallest files within the limits.
    asort($estimates);
    $candidates = array();
    $total = 0;
    foreach ($estimates as $id => $estimate) {
      $changeset = $by_id[$id]['changeset'];
      $skip = null;
      if (count($candidates) >= self::MAX_FILES ||
          $total + $estimate > self::MAX_TOTAL_BYTES) {
        $skip = 'diff-too-large';
      } else {
        $candidate = $this->newCandidate($changeset) + $by_id[$id];
        if (!phutil_is_utf8((string)$candidate['old']) ||
            !phutil_is_utf8((string)$candidate['new'])) {
          $skip = 'not-utf8';
        } else if (strlen((string)$candidate['old']) > self::MAX_FILE_BYTES ||
            strlen((string)$candidate['new']) > self::MAX_FILE_BYTES) {
          $skip = 'too-large';
        } else if ($total + $candidate['bytes'] > self::MAX_TOTAL_BYTES) {
          $skip = 'diff-too-large';
        }
      }
      if ($skip !== null) {
        $summary->setFileInfo(
          $id,
          array(
            'path' => $changeset->getFilename(),
            'status' => 'skipped',
            'reason' => $skip,
          ));
        continue;
      }
      $total += $candidate['bytes'];
      $candidates[$id] = $candidate;
    }

    // Headers in the diff tell about the classes all its files use.
    $headers = array();
    $header_bytes = 0;
    foreach ($candidates as $candidate) {
      $path = $candidate['changeset']->getFilename();
      $text = $candidate['new'];
      if ($text !== null && preg_match('/\.(h|hh|hpp|hxx)\z/', $path) &&
          $header_bytes + strlen($text) <= self::MAX_CONTEXT_BYTES) {
        $headers[$path] = $text;
        $header_bytes += strlen($text);
      }
    }

    $files = array();
    $bodies = array();
    foreach ($this->newBatches($candidates) as $batch) {
      $results = $this->analyzeBatch($summary, $candidates, $batch, $headers);
      foreach ($results as $id => $sides) {
        $files[$id] = $sides;
        foreach ($sides as $side => $analysis) {
          $bodies[$id][$side] = self::getBodyHashes(
            $analysis,
            $candidates[$id][$side]);
        }
      }
      // The text isn't needed any more.
      foreach ($batch as $id) {
        $candidates[$id]['old'] = null;
        $candidates[$id]['new'] = null;
      }
    }

    // If nothing could be analyzed, something is wrong with the analyzer
    // rather than with the files, e.g. it is missing during a deploy: let
    // the worker retry.
    if ($candidates && !$files) {
      throw $this->lastAnalyzerError;
    }

    $this->computeEvents($summary, $candidates, $files, $bodies);
    $this->computeUses($summary, $candidates, $files);

    foreach ($changesets as $changeset) {
      $info = $summary->getFileInfo($changeset->getID());
      $status = idx($info, 'status');
      if ($status !== 'ok' && $status !== 'unsupported' &&
          $status !== 'excluded') {
        $summary->setStatus(CodeNavDiffSummary::STATUS_PARTIAL);
        break;
      }
    }

    return array($summary, $files);
  }

  /**
   * Rebuild a changeset's old and new text.
   */
  private function newCandidate(DifferentialChangeset $changeset) {
    $text = CodeNavChangesetText::newFromHunks(
      $changeset->getHunks(),
      (int)$changeset->getChangeType());
    if ($text->shouldCompleteFromBase()) {
      $this->completeFromBase($changeset, $text);
    }

    $old = $text->getOldLines() ? $text->renderOldFile() : null;
    $new = $text->getNewLines() ? $text->renderNewFile() : null;

    return array(
      'complete' => $text->getIsComplete(),
      'added' => $text->getAddedLines(),
      'removed' => $text->getRemovedLines(),
      'old' => $old,
      'new' => $new,
      'bytes' => strlen((string)$old) + strlen((string)$new),
    );
  }

  /**
   * Split the files into batches of at most MAX_BATCH_BYTES, keeping each
   * file's sides together. A file larger than that is a batch of its own.
   *
   * @return list<list<int>> Changeset IDs.
   */
  private function newBatches(array $candidates) {
    $batches = array();
    $batch = array();
    $bytes = 0;
    foreach ($candidates as $id => $candidate) {
      if ($batch && $bytes + $candidate['bytes'] > $this->maxBatchBytes) {
        $batches[] = $batch;
        $batch = array();
        $bytes = 0;
      }
      $batch[] = $id;
      $bytes += $candidate['bytes'];
    }
    if ($batch) {
      $batches[] = $batch;
    }
    return $batches;
  }

  /**
   * Run the analyzer on a batch of files. If it fails, the batch's files are
   * marked as failed and the other batches still count.
   *
   * @return map<int, map<string, CodeNavFileAnalysis>>
   */
  private function analyzeBatch(
    CodeNavDiffSummary $summary,
    array $candidates,
    array $batch,
    array $headers
  ) {
    $request = array();
    foreach ($batch as $id) {
      $candidate = $candidates[$id];
      $path = $candidate['changeset']->getFilename();
      foreach (array('old', 'new') as $side) {
        if ($candidate[$side] === null) {
          continue;
        }
        $request[] = array(
          'id' => $id.':'.$side,
          'path' => $path,
          'language' => $candidate['language'],
          'text' => $candidate[$side],
          'complete' => $candidate['complete'],
        );
      }
    }
    $contexts = $this->loadContextFiles($candidates, $batch, $headers);
    foreach ($contexts as $context) {
      $request[] = $context;
    }

    try {
      $results = $this->analyzer->analyze($request);
    } catch (Exception $ex) {
      $this->lastAnalyzerError = $ex;
      foreach ($batch as $id) {
        $summary->setFileInfo(
          $id,
          array(
            'path' => $candidates[$id]['changeset']->getFilename(),
            'status' => 'error',
            'reason' => 'analyzer-failed',
          ));
      }
      return array();
    }
    $summary->setAnalyzerVersion($this->analyzer->getVersion());

    $files = array();
    foreach ($batch as $id) {
      $sides = array();
      $status = 'ok';
      foreach (array('old', 'new') as $side) {
        $result = idx($results, $id.':'.$side);
        if (!$result) {
          continue;
        }
        $analysis = CodeNavFileAnalysis::newFromAnalyzerResult($result);
        $sides[$side] = $analysis;
        if ($analysis->getStatus() !== 'ok') {
          $status = $analysis->getStatus();
        }
      }
      $files[$id] = $sides;
      $summary->setFileInfo(
        $id,
        array(
          'path' => $candidates[$id]['changeset']->getFilename(),
          'status' => $status,
        ));
    }
    return $files;
  }

  private function isExcluded($path) {
    foreach (self::$excludedDirectories as $directory) {
      if (strncmp($path, $directory, strlen($directory)) === 0 ||
          strpos($path, '/'.$directory) !== false) {
        return true;
      }
    }
    return (bool)preg_match('/\.min\.js\z/', $path);
  }

  /**
   * Fill in a file the hunks don't show completely from the repository at
   * the diff's base commit, if the commit is there. Stacked diffs are often
   * based on commits that only exist in the author's checkout.
   */
  private function completeFromBase(
    DifferentialChangeset $changeset,
    CodeNavChangesetText $text
  ) {
    $base = $this->getBaseCommit();
    if ($base === null) {
      return;
    }
    $old_path = $changeset->getOldFile();
    if (!phutil_nonempty_string($old_path)) {
      $old_path = $changeset->getFilename();
    }
    $content = $this->readFileAtCommit($base, $old_path);
    if ($content !== null) {
      $text->completeFromBase($content);
    }
  }

  /**
   * Headers that tell the analyzer about the classes a batch's files use:
   * each source file's own header, and the headers in the diff itself.
   *
   * @param list<int> $batch Changeset IDs.
   * @param map<string, string> $headers Headers in the diff, by path.
   * @return list<dict> Context files for the analyzer.
   */
  private function loadContextFiles(
    array $candidates,
    array $batch,
    array $headers
  ) {
    // Each source file's own header first: it matters most.
    $wanted = array();
    foreach ($batch as $id) {
      $path = $candidates[$id]['changeset']->getFilename();
      if (preg_match('/\.(cpp|cc|cxx|mm|c)\z/', $path)) {
        $wanted[] = preg_replace('/\.[^.\/]+\z/', '.h', $path);
      }
    }
    foreach ($headers as $path => $text) {
      $wanted[] = $path;
    }

    $context = array();
    $bytes = 0;
    foreach (array_unique($wanted) as $path) {
      if (isset($headers[$path])) {
        $text = $headers[$path];
      } else {
        $text = $this->readRepositoryFile($path);
      }
      if ($text === null || strlen($text) > self::MAX_FILE_BYTES ||
          $bytes + strlen($text) > self::MAX_CONTEXT_BYTES) {
        continue;
      }
      $bytes += strlen($text);
      $context[] = array(
        'id' => 'context:'.$path,
        'path' => $path,
        'language' => 'cpp',
        'text' => $text,
        'context' => true,
      );
    }
    return $context;
  }

  /**
   * The diff's base commit, if it names one. Anything else, e.g. an option
   * like "--output=...", is never passed to git: any user can upload a diff
   * with any base.
   */
  private function getBaseCommit() {
    $base = $this->diff->getSourceControlBaseRevision();
    if (!is_string($base) || !self::isCommitHash($base)) {
      return null;
    }
    return $base;
  }

  public static function isCommitHash($commit) {
    return (bool)preg_match('/^[0-9a-f]{7,40}\z/', $commit);
  }

  /**
   * A file at the diff's base commit, or else on the default branch.
   */
  private function readRepositoryFile($path) {
    $base = $this->getBaseCommit();
    if ($base !== null) {
      $text = $this->readFileAtCommit($base, $path);
      if ($text !== null) {
        return $text;
      }
    }
    if ($this->repository && $this->repository->isGit()) {
      $branch = $this->repository->getDefaultBranch();
      if (phutil_nonempty_string($branch) &&
          preg_match('(^[A-Za-z0-9_][A-Za-z0-9_./-]*\z)', $branch)) {
        return $this->readFileAtCommit('refs/heads/'.$branch, $path);
      }
    }
    return null;
  }

  /**
   * @param string $commit A commit hash or a ref, which must not start with
   *   "-".
   */
  private function readFileAtCommit($commit, $path) {
    $repository = $this->repository;
    if (!$repository || !$repository->isGit()) {
      return null;
    }
    $local = $repository->getLocalPath();
    if (!phutil_nonempty_string($local) || !Filesystem::pathExists($local)) {
      return null;
    }

    // Output past the limit is discarded, not kept in memory: a file too
    // big to analyze is only read far enough to tell.
    try {
      list($err, $stdout) = $repository
        ->getLocalCommandFuture(
          'cat-file blob --end-of-options %s',
          $commit.':'.$path)
        ->setTimeout(self::GIT_TIMEOUT)
        ->setStdoutSizeLimit(self::MAX_FILE_BYTES + 1)
        ->resolve();
    } catch (Exception $ex) {
      return null;
    }
    // Text that isn't UTF-8 can't be sent to the analyzer.
    if ($err || strlen($stdout) > self::MAX_FILE_BYTES ||
        !phutil_is_utf8($stdout)) {
      return null;
    }
    return $stdout;
  }

  /**
   * Work out which symbols the diff introduces, removes, or whose signature
   * or body it changes. Symbols are matched across all files by key, so
   * moving a function to another file is neither.
   */
  private function computeEvents(
    CodeNavDiffSummary $summary,
    array $candidates,
    array $files,
    array $bodies
  ) {
    $sides = array('old' => array(), 'new' => array());
    foreach ($files as $id => $file_sides) {
      $path = $candidates[$id]['changeset']->getFilename();
      $changed = array(
        'old' => $candidates[$id]['removed'],
        'new' => $candidates[$id]['added'],
      );
      foreach ($file_sides as $side => $analysis) {
        foreach ($analysis->getDefinitions() as $index => $def) {
          $def['changesetID'] = (int)$id;
          $def['path'] = $path;
          $def['side'] = $side;
          $def['changed'] = isset($changed[$side][$def['line']]);
          $def['body'] = $bodies[$id][$side][$index];
          $sides[$side][$def['key']][] = $def;
          $summary->addKnownKey($def['key']);
        }
      }
    }

    foreach ($sides['new'] as $key => $defs) {
      if (isset($sides['old'][$key])) {
        continue;
      }
      $def = self::pickDefinition($defs, true);
      if ($def) {
        $summary->addEvent(
          self::newEvent(CodeNavDiffSummary::EVENT_INTRODUCED, $def));
      }
    }

    foreach ($sides['old'] as $key => $defs) {
      if (isset($sides['new'][$key])) {
        continue;
      }
      $def = self::pickDefinition($defs, true);
      if ($def) {
        $summary->addEvent(
          self::newEvent(CodeNavDiffSummary::EVENT_REMOVED, $def));
      }
    }

    foreach ($sides['new'] as $key => $new_defs) {
      $old_defs = idx($sides['old'], $key);
      if (!$old_defs) {
        continue;
      }

      // A signature that disappeared means callers may need updating. The
      // signatures decide, not which lines changed: a parameter added on a
      // declaration's second line changes it too.
      $old_signatures = self::getSignatures($old_defs);
      $new_signatures = self::getSignatures($new_defs);
      $gone = array_diff_key($old_signatures, $new_signatures);
      $added = array_diff_key($new_signatures, $old_signatures);
      if ($gone && $new_signatures) {
        $def = self::pickChangedDefinition(
          self::filterBySignatures($new_defs, $added) ?: $new_defs);
        $event = self::newEvent(CodeNavDiffSummary::EVENT_SIGNATURE, $def);
        $event['oldSignature'] = head($gone);
        $event['newSignature'] = $added ? head($added) : head($new_signatures);
        $summary->addEvent($event);
        continue;
      }

      // An added overload changes nothing for callers of the others.
      if ($added) {
        $def = self::pickChangedDefinition(
          self::filterBySignatures($new_defs, $added));
        $event = self::newEvent(CodeNavDiffSummary::EVENT_OVERLOAD, $def);
        $event['newSignature'] = head($added);
        $summary->addEvent($event);
      }

      // Only bodies of functions that existed before changed, and only
      // functions and variables have bodies that matter to their uses: a
      // class with a changed member is not a changed class.
      if (isset(self::$containerKinds[head($new_defs)['kind']])) {
        continue;
      }
      foreach ($new_defs as $def) {
        if ($def['body'] === null) {
          continue;
        }
        // Each overload is compared with itself only.
        $old_bodies = array();
        foreach ($old_defs as $old_def) {
          if ($old_def['body'] !== null &&
              self::isSameOverload($old_def, $def)) {
            $old_bodies[] = $old_def['body'];
          }
        }
        if ($old_bodies && !in_array($def['body'], $old_bodies, true)) {
          $summary->addEvent(
            self::newEvent(CodeNavDiffSummary::EVENT_BODY, $def));
          break;
        }
      }
    }
  }

  private static function isSameOverload(array $a, array $b) {
    if ($a['signature'] === null || $b['signature'] === null) {
      return $a['signature'] === $b['signature'];
    }
    return self::normalizeSignature($a['signature']) ===
      self::normalizeSignature($b['signature']);
  }

  /**
   * Hashes of the definitions' texts, to tell whether their bodies or
   * initializers changed (see @{method:getBodyText}). The text itself is
   * dropped once a batch is analyzed.
   *
   * @return list<string|null> By definition, null for declarations.
   */
  private static function getBodyHashes(
    CodeNavFileAnalysis $analysis,
    $text
  ) {
    $lines = phutil_split_lines((string)$text, false);
    $hashes = array();
    foreach ($analysis->getDefinitions() as $index => $def) {
      $hashes[$index] = $def['declaration'] ? null :
        md5(self::getBodyText($def, $lines));
    }
    return $hashes;
  }

  /**
   * A definition's text without its parameter list, with whitespace
   * collapsed. This includes its first line, as in "int f() { return 1; }",
   * and lines that were only removed, but renaming a parameter changes
   * nothing.
   *
   * @param list<string> $lines The file, from its first line.
   */
  private static function getBodyText(array $def, array $lines) {
    $count = $def['endLine'] - $def['line'] + 1;
    $text = implode("\n", array_slice($lines, $def['line'] - 1, $count));
    $text = trim(preg_replace('/\s+/', ' ', $text));
    // The analyzer collapses whitespace in signatures the same way.
    $signature = $def['signature'];
    if ($signature !== null) {
      $position = strpos($text, $signature);
      if ($position !== false) {
        $text = substr_replace($text, '', $position, strlen($signature));
      }
    }
    return $text;
  }

  /**
   * The definitions whose signatures are among the given ones.
   *
   * @param map<string, string> $signatures Keyed by normalized signature.
   */
  private static function filterBySignatures(array $defs, array $signatures) {
    $out = array();
    foreach ($defs as $def) {
      if ($def['signature'] !== null &&
          isset($signatures[self::normalizeSignature($def['signature'])])) {
        $out[] = $def;
      }
    }
    return $out;
  }

  /**
   * The definition to point at for a change: preferably one whose first
   * line changed, then a definition over a declaration, then the first.
   */
  private static function pickChangedDefinition(array $defs) {
    $best = null;
    $best_score = -1;
    foreach ($defs as $def) {
      $score = ($def['changed'] ? 2 : 0) + ($def['declaration'] ? 0 : 1);
      if ($score > $best_score) {
        $best = $def;
        $best_score = $score;
      }
    }
    return $best;
  }

  /**
   * The definition to show for a symbol: one on a changed line if asked,
   * preferring a definition over a declaration.
   */
  private static function pickDefinition(array $defs, $must_be_changed) {
    $best = null;
    foreach ($defs as $def) {
      if ($must_be_changed && !$def['changed']) {
        continue;
      }
      if ($best === null || ($best['declaration'] && !$def['declaration'])) {
        $best = $def;
      }
    }
    return $best;
  }

  private static function newEvent($type, array $def) {
    return array(
      'type' => $type,
      'key' => $def['key'],
      'name' => self::getBaseName($def['key']),
      'kind' => $def['kind'],
      'changesetID' => $def['changesetID'],
      'path' => $def['path'],
      'side' => $def['side'],
      'line' => $def['line'],
      'endLine' => $def['endLine'],
    );
  }

  /**
   * @return map<string, string> Normalized signatures (without parameter
   *   names and default values) to the signature as written.
   */
  private static function getSignatures(array $defs) {
    $signatures = array();
    foreach ($defs as $def) {
      if ($def['signature'] === null) {
        continue;
      }
      $normalized = self::normalizeSignature($def['signature']);
      $signatures[$normalized] = $def['signature'];
    }
    return $signatures;
  }

  /**
   * "(const nsAString& aName, int aCount = 0)" -> "(const nsAString&,int)".
   * Renaming a parameter or changing a default doesn't change what callers
   * pass.
   */
  public static function normalizeSignature($signature) {
    $inner = trim($signature);
    if (substr($inner, 0, 1) === '(' && substr($inner, -1) === ')') {
      $inner = substr($inner, 1, -1);
    }

    $params = array();
    $depth = 0;
    $current = '';
    $length = strlen($inner);
    for ($ii = 0; $ii < $length; $ii++) {
      $c = $inner[$ii];
      if ($c === '(' || $c === '<' || $c === '[' || $c === '{') {
        $depth++;
      } else if ($c === ')' || $c === '>' || $c === ']' || $c === '}') {
        $depth--;
      } else if ($c === ',' && $depth === 0) {
        $params[] = $current;
        $current = '';
        continue;
      }
      $current .= $c;
    }
    if (trim($current) !== '') {
      $params[] = $current;
    }

    $normalized = array();
    foreach ($params as $param) {
      // Drop a default value.
      $param = preg_replace('/\s*=.*\z/s', '', $param);
      $param = trim(preg_replace('/\s+/', ' ', $param));
      $normalized[] = str_replace(' ', '', self::dropParameterName($param));
    }
    return '('.implode(',', $normalized).')';
  }

  // Words that are part of a type, never a parameter's name.
  private static $typeKeywords = array(
    'auto' => true,
    'bool' => true,
    'char' => true,
    'char8_t' => true,
    'char16_t' => true,
    'char32_t' => true,
    'const' => true,
    'double' => true,
    'float' => true,
    'int' => true,
    'long' => true,
    'short' => true,
    'signed' => true,
    'unsigned' => true,
    'void' => true,
    'volatile' => true,
    'wchar_t' => true,
  );

  /**
   * "const Foo& aFoo" -> "const Foo&", but "unsigned int" and "const Foo"
   * stay: their last word is part of the type.
   */
  private static function dropParameterName($param) {
    $matches = null;
    if (!preg_match('/^(.*?)\s*\b([A-Za-z_]\w*)\z/s', $param, $matches)) {
      return $param;
    }
    list(, $type, $name) = $matches;
    if ($type === '' || isset(self::$typeKeywords[$name])) {
      return $param;
    }
    // A qualified name, e.g. "dom::Element".
    if (substr($type, -1) === ':') {
      return $param;
    }
    // Only words that need another word for a type come before, e.g.
    // "const Foo" or "struct Foo".
    $modifiers = '(?:const|volatile|struct|class|enum|union|typename)';
    if (preg_match('/^(?:'.$modifiers.'\s*)+\z/', $type)) {
      return $param;
    }
    return $type;
  }

  private static function getBaseName($key) {
    $name = preg_replace('/\A\w+:/', '', $key);
    $parts = preg_split('/::|\./', $name);
    return last($parts);
  }

  /**
   * Record the identifiers on added lines that may refer to symbols.
   */
  private function computeUses(
    CodeNavDiffSummary $summary,
    array $candidates,
    array $files
  ) {
    foreach ($files as $id => $sides) {
      if (!isset($sides['new'])) {
        continue;
      }
      $added = $candidates[$id]['added'];
      $path = $candidates[$id]['changeset']->getFilename();
      foreach ($sides['new']->getOccurrences() as $occ) {
        if (!isset($added[$occ['line']])) {
          continue;
        }
        $roles = array('other', 'member', 'qualified', 'type');
        if (!in_array($occ['role'], $roles, true)) {
          continue;
        }
        if ($occ['resolved'] === null && !$occ['candidates']) {
          continue;
        }
        $summary->addUse($occ['name'], array(
          'changesetID' => (int)$id,
          'path' => $path,
          'line' => $occ['line'],
          'col' => $occ['col'],
          'enclosing' => $occ['enclosing'],
          'resolved' => $occ['resolved'],
          'candidates' => array_slice($occ['candidates'], 0, 8),
        ));
      }
    }
  }
}
