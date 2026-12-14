<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavDiffAnalysisEngineTestCase extends PhabricatorTestCase {

  public static function newChangeset(
    $id,
    $path,
    array $hunks,
    $type = DifferentialChangeType::TYPE_CHANGE
  ) {
    $changeset = id(new DifferentialChangeset())
      ->setFilename($path)
      ->setChangeType($type)
      ->setFileType(DifferentialChangeType::FILE_TEXT)
      ->attachHunks($hunks);
    $changeset->setID($id);
    return $changeset;
  }

  public static function newDefinition($key, $line, array $more = array()) {
    return $more + array(
      'key' => $key,
      'name' => last(explode('::', $key)),
      'kind' => 'function',
      'line' => $line,
      'col' => 0,
      'endLine' => $line,
      'declaration' => false,
    );
  }

  public static function newOccurrence($name, $line, array $more = array()) {
    return $more + array(
      'name' => $name,
      'line' => $line,
      'col' => 2,
      'len' => strlen($name),
      'role' => 'other',
    );
  }

  /**
   * An analyzer that returns canned results by file ID.
   */
  private function newAnalyzer(array $results) {
    return new class($results) {
      private $results;
      public $requests = array();
      // Requests with one of these file IDs fail, like a crashing analyzer.
      public $failOn = array();

      public function __construct(array $results) {
        $this->results = $results;
      }

      public function analyze(array $files) {
        $this->requests[] = $files;
        foreach ($files as $file) {
          if (in_array($file['id'], $this->failOn, true)) {
            throw new Exception(pht('The analyzer crashed.'));
          }
        }
        $out = array();
        foreach ($files as $file) {
          if (!idx($file, 'context')) {
            $out[$file['id']] = idx($this->results, $file['id'], array(
              'id' => $file['id'],
              'status' => 'ok',
            )) + array('id' => $file['id'], 'status' => 'ok');
          }
        }
        return $out;
      }

      public function getVersion() {
        return 'test';
      }
    };
  }

  private function analyze(array $changesets, array $results) {
    $engine = id(new CodeNavDiffAnalysisEngine(new DifferentialDiff(), null))
      ->setAnalyzer($this->newAnalyzer($results));
    return $engine->analyze($changesets);
  }

  private function getEvents(CodeNavDiffSummary $summary) {
    $events = array();
    foreach ($summary->getEvents() as $event) {
      $events[] = $event['type'].' '.$event['key'];
    }
    sort($events);
    return $events;
  }

  public function testEvents() {
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      '-void Gone() {}',
      '-void Sig(int aCount) {}',
      '-void Renamed(int aCount) {}',
      '+void Added() {}',
      '+void Sig(int aCount, bool aFlag = false) {}',
      '+void Renamed(int aNumber) {}',
      ' void Overload(int) {}',
      '+void Overload(bool) {}',
      ' int Body() {',
      '-  return 1;',
      '+  return 2;',
      ' }',
      ' int Same() { return 0; }',
      '-void Moved() {}',
    ));
    $changesets = array(
      self::newChangeset(1, 'Foo.cpp', array($hunk)),
      self::newChangeset(2, 'Bar.cpp', array(
        CodeNavChangesetTextTestCase::newHunk(0, 1, array('+void Moved() {}')),
      ), DifferentialChangeType::TYPE_ADD),
    );

    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:Gone', 1, array('signature' => '()')),
        self::newDefinition('cpp:Sig', 2, array('signature' => '(int aCount)')),
        self::newDefinition('cpp:Renamed', 3, array(
          'signature' => '(int aCount)',
        )),
        self::newDefinition('cpp:Overload', 4, array('signature' => '(int)')),
        self::newDefinition('cpp:Body', 5, array(
          'endLine' => 7,
          'signature' => '()',
        )),
        self::newDefinition('cpp:Same', 8, array('signature' => '()')),
        self::newDefinition('cpp:Moved', 9, array('signature' => '()')),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:Added', 1, array('signature' => '()')),
        self::newDefinition('cpp:Sig', 2, array(
          'signature' => '(int aCount, bool aFlag = false)',
        )),
        self::newDefinition('cpp:Renamed', 3, array(
          'signature' => '(int aNumber)',
        )),
        self::newDefinition('cpp:Overload', 4, array('signature' => '(int)')),
        self::newDefinition('cpp:Overload', 5, array('signature' => '(bool)')),
        self::newDefinition('cpp:Body', 6, array(
          'endLine' => 8,
          'signature' => '()',
        )),
        self::newDefinition('cpp:Same', 9, array('signature' => '()')),
      )),
      '2:new' => array('definitions' => array(
        self::newDefinition('cpp:Moved', 1, array('signature' => '()')),
      )),
    );

    list($summary) = $this->analyze($changesets, $results);

    $this->assertEqual(
      array(
        'body cpp:Body',
        'introduced cpp:Added',
        'overload cpp:Overload',
        'removed cpp:Gone',
        'signature cpp:Sig',
      ),
      $this->getEvents($summary),
      pht('A moved function and a renamed parameter are not events.'));

    foreach ($summary->getEvents() as $event) {
      if ($event['type'] === CodeNavDiffSummary::EVENT_SIGNATURE) {
        $this->assertEqual('(int aCount)', $event['oldSignature']);
      }
      if ($event['type'] === CodeNavDiffSummary::EVENT_REMOVED) {
        $this->assertEqual('old', $event['side']);
      }
    }

    $this->assertTrue($summary->isKnownKey('cpp:Same'));
    $this->assertEqual(CodeNavDiffSummary::STATUS_OK, $summary->getStatus());
  }

  public function testBodyChangesOnTheFirstLine() {
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      '-int F(int aOld) { return 1; }',
      '+int F(int aNew) { return 2; }',
      '-int gValue = 1;',
      '+int gValue = 2;',
      '-int G(int aOld) { return 1; }',
      '+int G(int aNew) { return 1; }',
    ));
    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:F', 1, array('signature' => '(int aOld)')),
        self::newDefinition('cpp:gValue', 2, array('kind' => 'variable')),
        self::newDefinition('cpp:G', 3, array('signature' => '(int aOld)')),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:F', 1, array('signature' => '(int aNew)')),
        self::newDefinition('cpp:gValue', 2, array('kind' => 'variable')),
        self::newDefinition('cpp:G', 3, array('signature' => '(int aNew)')),
      )),
    );

    list($summary) = $this->analyze(
      array(self::newChangeset(1, 'a.cpp', array($hunk))),
      $results);
    $this->assertEqual(
      array('body cpp:F', 'body cpp:gValue'),
      $this->getEvents($summary),
      pht('Renaming a parameter is not a body change.'));
  }

  public function testBodyChangesThatOnlyRemoveLines() {
    // The (bool) overload loses a statement, the (int) one is kept.
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      ' void F(int) {',
      '   A();',
      ' }',
      ' void F(bool) {',
      '   A();',
      '-  B();',
      ' }',
    ));
    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:F', 1, array(
          'endLine' => 3,
          'signature' => '(int)',
        )),
        self::newDefinition('cpp:F', 4, array(
          'endLine' => 7,
          'signature' => '(bool)',
        )),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:F', 1, array(
          'endLine' => 3,
          'signature' => '(int)',
        )),
        self::newDefinition('cpp:F', 4, array(
          'endLine' => 6,
          'signature' => '(bool)',
        )),
      )),
    );

    list($summary) = $this->analyze(
      array(self::newChangeset(1, 'a.cpp', array($hunk))),
      $results);
    $this->assertEqual(array('body cpp:F'), $this->getEvents($summary));
    $event = head($summary->getEvents());
    $this->assertEqual('new', $event['side']);
    $this->assertEqual(4, $event['line']);
  }

  public function testSignatureChangeOnContinuationLine() {
    // SVGContentUtils::ParseNumberWithUnit gets a parameter on the second
    // line of its declaration and definition; their first lines are kept.
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      ' bool ParseNumberWithUnit(const nsAString& aString,',
      '-                         NumberWithUnit& aResult) {',
      '+                         NumberWithUnit& aResult,',
      '+                         UnitParseMode aMode) {',
      '   return true;',
      ' }',
    ));
    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:ParseNumberWithUnit', 1, array(
          'endLine' => 4,
          'signature' =>
            '(const nsAString& aString, NumberWithUnit& aResult)',
        )),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:ParseNumberWithUnit', 1, array(
          'endLine' => 5,
          'signature' =>
            '(const nsAString& aString, NumberWithUnit& aResult, '.
            'UnitParseMode aMode)',
        )),
      )),
    );

    list($summary) = $this->analyze(
      array(self::newChangeset(1, 'SVGContentUtils.cpp', array($hunk))),
      $results);
    $this->assertEqual(
      array('signature cpp:ParseNumberWithUnit'),
      $this->getEvents($summary));
    $event = head($summary->getEvents());
    $this->assertEqual(1, $event['line']);
    $this->assertEqual(5, $event['endLine']);
  }

  public function testAddedOverloadIsNotABodyChange() {
    // ParseInteger(const nsAString&, int32_t&) stays, an overload for
    // nsACString is added after it.
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      ' bool ParseInteger(const nsAString& aString, int32_t& aValue) {',
      '   return true;',
      ' }',
      '+bool ParseInteger(const nsACString& aString, int32_t& aValue) {',
      '+  return true;',
      '+}',
    ));
    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:ParseInteger', 1, array(
          'endLine' => 3,
          'signature' => '(const nsAString& aString, int32_t& aValue)',
        )),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:ParseInteger', 1, array(
          'endLine' => 3,
          'signature' => '(const nsAString& aString, int32_t& aValue)',
        )),
        self::newDefinition('cpp:ParseInteger', 4, array(
          'endLine' => 6,
          'signature' => '(const nsACString& aString, int32_t& aValue)',
        )),
      )),
    );

    list($summary) = $this->analyze(
      array(self::newChangeset(1, 'SVGContentUtils.cpp', array($hunk))),
      $results);
    $this->assertEqual(
      array('overload cpp:ParseInteger'),
      $this->getEvents($summary));
    $event = head($summary->getEvents());
    $this->assertEqual(4, $event['line']);
    $this->assertEqual(
      '(const nsACString& aString, int32_t& aValue)',
      $event['newSignature']);
  }

  public function testChangedMembersDoNotChangeTheirClass() {
    $hunk = CodeNavChangesetTextTestCase::newHunk(1, 1, array(
      ' class SVGContentUtils {',
      '-  static bool IsUnitStart(char16_t aChar);',
      '+  static bool ParseNumberWithUnit(const nsAString& aString);',
      ' };',
    ));
    $results = array(
      '1:old' => array('definitions' => array(
        self::newDefinition('cpp:SVGContentUtils', 1, array(
          'kind' => 'class',
          'endLine' => 3,
        )),
      )),
      '1:new' => array('definitions' => array(
        self::newDefinition('cpp:SVGContentUtils', 1, array(
          'kind' => 'class',
          'endLine' => 3,
        )),
      )),
    );

    list($summary) = $this->analyze(
      array(self::newChangeset(1, 'SVGContentUtils.h', array($hunk))),
      $results);
    $this->assertEqual(array(), $this->getEvents($summary));
  }

  public function testEmptyOccurrencesAreDropped() {
    $file = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        self::newOccurrence('StrokeOptionFlags', 118, array('col' => 31)),
        self::newOccurrence('', 118, array('col' => 57, 'len' => 0)),
      ),
    ));
    $this->assertEqual(1, count($file->getOccurrences()));
    $this->assertEqual(null, $file->findOccurrence(118, 57, ''));
  }

  public function testUsesAreOnAddedLines() {
    $changesets = array(
      self::newChangeset(1, 'Foo.cpp', array(
        CodeNavChangesetTextTestCase::newHunk(1, 1, array(
          ' Init();',
          '+Init();',
          '+int x = y;',
        )),
      )),
    );
    $results = array(
      '1:new' => array('occurrences' => array(
        self::newOccurrence('Init', 1, array(
          'candidates' => array('cpp:Init'),
        )),
        self::newOccurrence('Init', 2, array(
          'candidates' => array('cpp:Foo::Init', 'cpp:Init'),
          'enclosing' => 'cpp:Foo::Bar',
          'call' => true,
        )),
        self::newOccurrence('x', 3, array('role' => 'local')),
      )),
    );

    list($summary) = $this->analyze($changesets, $results);

    $uses = $summary->getUses('Init');
    $this->assertEqual(1, count($uses));
    $this->assertEqual(2, $uses[0]['line']);
    $this->assertEqual('cpp:Foo::Bar', $uses[0]['enclosing']);
    $this->assertEqual(
      array(),
      $summary->getUses('x'),
      pht('Locals are not uses.'));
  }

  public function testUnsupportedAndExcludedFiles() {
    $hunk = CodeNavChangesetTextTestCase::newHunk(0, 1, array('+x'));
    $changesets = array(
      self::newChangeset(1, 'README.md', array($hunk),
        DifferentialChangeType::TYPE_ADD),
      self::newChangeset(2, 'third_party/lib/a.cpp', array($hunk),
        DifferentialChangeType::TYPE_ADD),
      self::newChangeset(3, 'dom/a.cpp', array($hunk),
        DifferentialChangeType::TYPE_ADD),
    );

    $analyzer = $this->newAnalyzer(array());
    $engine = id(new CodeNavDiffAnalysisEngine(new DifferentialDiff(), null))
      ->setAnalyzer($analyzer);
    list($summary, $files) = $engine->analyze($changesets);

    $this->assertEqual('unsupported', idx($summary->getFileInfo(1), 'status'));
    $this->assertEqual('excluded', idx($summary->getFileInfo(2), 'status'));
    $this->assertEqual(array(3), array_keys($files));
    $this->assertEqual(
      array('3:new'),
      ipull(head($analyzer->requests), 'id'),
      pht('An added file has no old side.'));
  }

  public function testFailingBatchesFailOnlyTheirFiles() {
    $hunk = CodeNavChangesetTextTestCase::newHunk(0, 1, array('+int x;'));
    $changesets = array(
      self::newChangeset(1, 'a.cpp', array($hunk),
        DifferentialChangeType::TYPE_ADD),
      self::newChangeset(2, 'b.cpp', array($hunk),
        DifferentialChangeType::TYPE_ADD),
    );

    $analyzer = $this->newAnalyzer(array());
    $analyzer->failOn = array('2:new');
    $engine = id(new CodeNavDiffAnalysisEngine(new DifferentialDiff(), null))
      ->setAnalyzer($analyzer)
      ->setMaxBatchBytes(1);
    list($summary, $files) = $engine->analyze($changesets);

    $this->assertEqual(2, count($analyzer->requests), pht('One per file.'));
    $this->assertEqual(array(1), array_keys($files));
    $this->assertEqual('ok', idx($summary->getFileInfo(1), 'status'));
    $this->assertEqual('error', idx($summary->getFileInfo(2), 'status'));
    $this->assertEqual(
      CodeNavDiffSummary::STATUS_PARTIAL,
      $summary->getStatus());

    // If every batch fails, the analyzer is broken: the worker retries.
    $analyzer->failOn = array('1:new', '2:new');
    $caught = null;
    try {
      $engine->analyze($changesets);
    } catch (Exception $ex) {
      $caught = $ex;
    }
    $this->assertTrue($caught instanceof Exception);
  }

  public function testTextThatIsNotUTF8IsSkipped() {
    // Hunks are always UTF-8, but what is read from the repository and
    // paths may not be.
    $dir = Filesystem::createTemporaryDirectory();
    Filesystem::writeFile($dir.'/a.cpp', "#include \"a.h\"\nint a;\n");
    Filesystem::writeFile($dir.'/a.h', "// Gr\xFC\xDFe\nint f();\n");
    Filesystem::writeFile($dir.'/b.cpp', "// \xFC\nint b;\n");
    execx(
      'cd %s && git init -q && git add . && '.
      'git -c user.name=test -c user.email=test@example.com '.
      'commit -q -m test',
      $dir);
    list($base) = execx('git -C %s rev-parse HEAD', $dir);

    $repository = id(new PhabricatorRepository())
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->setLocalPath($dir);
    $diff = id(new DifferentialDiff())
      ->setSourceControlBaseRevision(trim($base));

    $changesets = array(
      self::newChangeset(1, 'a.cpp', array(
        CodeNavChangesetTextTestCase::newHunk(
          2,
          2,
          array('-int a;', '+int A;')),
      )),
      self::newChangeset(2, 'b.cpp', array(
        CodeNavChangesetTextTestCase::newHunk(
          2,
          2,
          array('-int b;', '+int B;')),
      )),
      self::newChangeset(3, "c\xFC.cpp", array(
        CodeNavChangesetTextTestCase::newHunk(0, 1, array('+int c;')),
      ), DifferentialChangeType::TYPE_ADD),
    );

    $analyzer = $this->newAnalyzer(array());
    $engine = id(new CodeNavDiffAnalysisEngine($diff, $repository))
      ->setAnalyzer($analyzer);
    list($summary, $files) = $engine->analyze($changesets);
    Filesystem::remove($dir);

    $request = head($analyzer->requests);
    phutil_json_encode($request);
    $this->assertEqual(
      array('1:old', '1:new', '2:old', '2:new'),
      ipull($request, 'id'),
      pht('The header is left out, and the file with a bad path.'));
    $request = ipull($request, null, 'id');
    $this->assertTrue(
      $request['1:new']['complete'],
      pht('Completed from the repository.'));
    $this->assertFalse(
      $request['2:new']['complete'],
      pht('Not completed from text that is not UTF-8.'));

    $this->assertEqual(array(1, 2), array_keys($files));
    $info = $summary->getFileInfo(3);
    $this->assertEqual('skipped', idx($info, 'status'));
    $this->assertEqual('not-utf8', idx($info, 'reason'));

    // The summary can be stored.
    phutil_json_encode($summary->toDictionary());
  }

  public function testOnlyCommitHashesReachGit() {
    $this->assertTrue(CodeNavDiffAnalysisEngine::isCommitHash('0123abcd'));
    $this->assertTrue(
      CodeNavDiffAnalysisEngine::isCommitHash(str_repeat('a', 40)));
    $bad = array(
      '--output=/tmp/x',
      '-p',
      'HEAD',
      'abc',
      '0123abcd ',
      "0123abcd\n",
      'main',
      str_repeat('a', 41),
    );
    foreach ($bad as $base) {
      $this->assertFalse(
        CodeNavDiffAnalysisEngine::isCommitHash($base),
        $base);
    }
  }

  public function testFindOccurrenceNeedsTheRightColumn() {
    // "a.x = x;": the member at column 2, the local at column 6.
    $file = CodeNavFileAnalysis::newFromAnalyzerResult(array(
      'status' => 'ok',
      'occurrences' => array(
        self::newOccurrence('a', 4, array('col' => 0, 'role' => 'local')),
        self::newOccurrence('x', 4, array('col' => 2, 'role' => 'member')),
        self::newOccurrence('x', 4, array('col' => 6, 'role' => 'local')),
      ),
    ));
    $this->assertEqual('member', idx($file->findOccurrence(4, 2, 'x'), 'role'));
    $this->assertEqual('local', idx($file->findOccurrence(4, 7, 'x'), 'role'));
    $this->assertEqual(
      null,
      $file->findOccurrence(4, 12, 'x'),
      pht('A column far from both uses is ambiguous.'));
    $this->assertEqual(
      null,
      $file->findOccurrence(4, null, 'x'),
      pht('So is no column.'));
    $this->assertEqual(
      'local',
      idx($file->findOccurrence(4, 30, 'a'), 'role'),
      pht('A name used once on its line needs no column.'));
  }

  public function testNormalizeSignature() {
    $cases = array(
      '(int aCount)' => '(int)',
      '(const nsAString& aName, int aCount = 0)' => '(constnsAString&,int)',
      '(RefPtr<Element> aElement)' => '(RefPtr<Element>)',
      '(int)' => '(int)',
      '()' => '()',
      '(Foo* aFoo, Callback<void(int)> aCallback)' =>
        '(Foo*,Callback<void(int)>)',
      // Unnamed parameters whose types have several words.
      '(unsigned int)' => '(unsignedint)',
      '(unsigned long)' => '(unsignedlong)',
      '(long long)' => '(longlong)',
      '(const Foo)' => '(constFoo)',
      '(struct Foo)' => '(structFoo)',
      '(int const)' => '(intconst)',
      '(dom::Element)' => '(dom::Element)',
      '(unsigned aCount)' => '(unsigned)',
      '(unsigned long aCount)' => '(unsignedlong)',
      '(const Foo aFoo)' => '(constFoo)',
    );
    foreach ($cases as $input => $expected) {
      $this->assertEqual(
        $expected,
        CodeNavDiffAnalysisEngine::normalizeSignature($input),
        $input);
    }
  }

  public function testRealAnalyzer() {
    // E.g. a build outside the image: CODENAV_ANALYZER=/path/to/binary.
    $env = PhabricatorEnv::beginScopedEnv();
    $override = (string)getenv('CODENAV_ANALYZER');
    if (phutil_nonempty_string($override)) {
      $env->overrideEnvConfig('codenav.analyzer-path', $override);
    }

    $binary = CodeNavAnalyzer::getBinaryPath();
    if (!Filesystem::binaryExists($binary) && !is_executable($binary)) {
      $this->assertSkipped(pht('The analyzer "%s" is not installed.', $binary));
    }

    $changesets = array(
      self::newChangeset(7, 'dom/Foo.cpp', array(
        CodeNavChangesetTextTestCase::newHunk(1, 1, array(
          ' namespace mozilla {',
          '-void Foo::Old(int aCount) {}',
          '+void Foo::Old(int aCount, bool aFlag) {}',
          '+void Foo::New() { Old(1, true); }',
          ' }',
        )),
      )),
    );
    $engine = new CodeNavDiffAnalysisEngine(new DifferentialDiff(), null);
    list($summary, $files) = $engine->analyze($changesets);

    $this->assertEqual(
      array(
        'introduced cpp:mozilla::Foo::New',
        'signature cpp:mozilla::Foo::Old',
      ),
      $this->getEvents($summary));
    $uses = $summary->getUses('Old');
    $this->assertEqual('cpp:mozilla::Foo::New', $uses[0]['enclosing']);
    $this->assertEqual('cpp:mozilla::Foo::Old', $uses[0]['resolved']);

    // Stored and loaded again, the analysis still finds the occurrence.
    $stored = CodeNavFileAnalysis::newFromDictionary(
      phutil_json_decode(phutil_json_encode($files[7]['new']->toDictionary())));
    $occurrence = $stored->findOccurrence(3, 18, 'Old');
    $this->assertEqual('cpp:mozilla::Foo::Old', $occurrence['resolved']);
    $this->assertTrue($occurrence['call']);
  }
}
