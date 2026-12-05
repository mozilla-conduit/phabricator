<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

final class CodeNavSearchfoxTestCase extends PhabricatorTestCase {

  private function loadResult($fixture, $name) {
    $path = dirname(__FILE__).'/data/searchfox-'.$fixture.'.json';
    $response = phutil_json_decode(Filesystem::readFile($path));
    return CodeNavSearchfoxResult::newFromResponse($response, $name);
  }

  private function summarize(CodeNavSearchfoxResult $result) {
    $summary = array();
    foreach ($result->getEntries() as $entry) {
      $summary[] = implode(
        ' ',
        array(
          $entry['type'],
          $entry['symbol'],
          $entry['path'].':'.$entry['line'],
          $entry['pathKind'],
        ));
    }
    return $summary;
  }

  public function testDefinitionAndDeclaration() {
    $result = $this->loadResult(
      'crossing',
      'GetParentElementCrossingShadowRoot');

    $this->assertEqual(
      array(
        'def nsINode::GetParentElementCrossingShadowRoot '.
          'dom/base/nsINode.cpp:3998 normal',
        'decl nsINode::GetParentElementCrossingShadowRoot '.
          'dom/base/nsINode.h:1543 normal',
      ),
      $this->summarize($result),
      pht('Definitions and declarations are kept, uses are not.'));
    $this->assertFalse($result->getIsIncomplete());
  }

  public function testOnlyExactNamesAreKept() {
    $result = $this->loadResult('nsinode', 'nsINode');

    // The search also finds the constructor "nsINode::nsINode", whose name
    // matches as well, but not subclasses or superclasses.
    $this->assertEqual(
      array(
        'def interfaces::nonidl::nsINode '.
          'xpcom/rust/xpcom/src/interfaces/nonidl.rs:66 normal',
        'def nsINode dom/base/nsINode.h:442 normal',
        'def nsINode::nsINode dom/base/nsINode.cpp:347 normal',
        'decl nsINode::nsINode dom/base/nsINode.h:527 normal',
      ),
      $this->summarize($result));
    $this->assertTrue(
      $result->getIsIncomplete(),
      pht('Searchfox reported that it hit its result limit.'));
  }

  public function testAliases() {
    // C++ only has a "using" alias for nsAString, which Searchfox lists
    // apart from definitions. Its uses fill the result limit.
    $result = $this->loadResult('nsastring', 'nsAString');
    $this->assertEqual(
      array(
        'def nsAString xpcom/rust/nsstring/src/lib.rs:1229 normal',
        'alias nsAString xpcom/string/nsStringFwd.h:64 normal',
      ),
      $this->summarize($result));
    $this->assertTrue($result->getIsIncomplete());

    $this->assertEqual(
      array('alias nsAString xpcom/string/nsStringFwd.h:64 normal'),
      $this->summarize($result->newFilteredByLanguage('cpp')));
  }

  public function testNothingFoundMessage() {
    // Definitions in another language are not hidden by the result limit.
    $result = $this->loadResult('nsastring', 'nsAString');
    $this->assertEqual(
      'No JavaScript definition found.',
      CodeNavSearchfoxProvider::getNothingFoundMessage($result, 'js'));

    // Searchfox stopped before finding anything.
    $incomplete = CodeNavSearchfoxResult::newFromResponse(
      array('*limits*' => array('result count limit')),
      'nsAString');
    $this->assertEqual(
      'Too many results for an exact match.',
      CodeNavSearchfoxProvider::getNothingFoundMessage($incomplete, 'cpp'));

    $empty = CodeNavSearchfoxResult::newFromResponse(array(), 'nsAString');
    $this->assertEqual(
      'No C++ definition found.',
      CodeNavSearchfoxProvider::getNothingFoundMessage($empty, 'cpp'));
    $this->assertEqual(
      'No definition found.',
      CodeNavSearchfoxProvider::getNothingFoundMessage($empty, null));
  }

  public function testMatchingIsCaseSensitive() {
    $result = $this->loadResult('init', 'Init');

    foreach ($result->getEntries() as $entry) {
      $this->assertEqual(
        'Init',
        CodeNavSearchfoxResult::getSymbolBaseName($entry['symbol']),
        pht('Entry "%s" should be named exactly "Init".', $entry['symbol']));
    }

    $kinds = ipull($result->getEntries(), 'pathKind');
    $kinds = array_values(array_unique($kinds));
    $this->assertEqual(
      array('normal', 'test', 'third_party'),
      $kinds,
      pht('Product code comes before test and third-party code.'));

    $types = array_unique(ipull($result->getEntries(), 'type'));
    $this->assertTrue(
      in_array(CodeNavSearchfoxResult::TYPE_IDL, $types),
      pht('IDL entries are kept.'));
  }

  public function testLanguageForPath() {
    $cases = array(
      'dom/base/Element.h' => 'cpp',
      'dom/base/Element.cpp' => 'cpp',
      'widget/cocoa/nsChildView.mm' => 'cpp',
      'browser/Foo.sys.mjs' => 'js',
      'devtools/Foo.JS' => 'js',
      'toolkit/foo.ts' => 'js',
      'servo/lib.rs' => 'rust',
      'python/mach.py' => 'python',
      'mobile/Foo.kt' => 'jvm',
      'mobile/Foo.java' => 'jvm',
      'dom/webidl/Element.webidl' => null,
      'testing/test.html' => null,
      'Makefile' => null,
    );

    foreach ($cases as $path => $expect) {
      $this->assertEqual(
        $expect,
        CodeNavSearchfoxResult::getLanguageForPath($path),
        pht('Language of "%s".', $path));
    }
  }

  public function testFilterByLanguage() {
    $result = $this->loadResult('element', 'Element');

    $paths = ipull($result->newFilteredByLanguage('cpp')->getEntries(), 'path');
    $this->assertTrue((bool)$paths);
    foreach ($paths as $path) {
      $this->assertEqual(
        'cpp',
        CodeNavSearchfoxResult::getLanguageForPath($path),
        pht('C++ results should only be in C++ files, not "%s".', $path));
    }

    $paths = ipull($result->newFilteredByLanguage('js')->getEntries(), 'path');
    $this->assertTrue((bool)$paths);
    foreach ($paths as $path) {
      $this->assertEqual(
        'js',
        CodeNavSearchfoxResult::getLanguageForPath($path),
        pht('JavaScript results should only be in JS files, not "%s".', $path));
    }

    $this->assertEqual(
      $result->getEntries(),
      $result->newFilteredByLanguage(null)->getEntries(),
      pht('Without a language, nothing is filtered.'));

    $this->assertTrue(
      $result->newFilteredByLanguage('cpp')->getIsIncomplete(),
      pht('Filtering keeps the incomplete flag.'));
  }

  public function testFilterKeepsIDL() {
    $result = $this->loadResult('init', 'Init')->newFilteredByLanguage('cpp');

    $types = array_unique(ipull($result->getEntries(), 'type'));
    $this->assertTrue(
      in_array(CodeNavSearchfoxResult::TYPE_IDL, $types),
      pht('IDL entries are kept for every language.'));
  }

  public function testNoResults() {
    $result = $this->loadResult('none', 'doesNotExistXyz123');
    $this->assertEqual(array(), $result->getEntries());
    $this->assertFalse($result->getIsIncomplete());
  }

  public function testMalformedResponses() {
    $responses = array(
      'not an array' => 'oops',
      'groups not a map' => array('normal' => 'oops'),
      'files not a list' => array(
        'normal' => array('Definitions (Foo)' => 'oops'),
      ),
      'missing line number' => array(
        'normal' => array(
          'Definitions (Foo)' => array(
            array('path' => 'a.cpp', 'lines' => array(array('line' => 'x'))),
          ),
        ),
      ),
    );

    foreach ($responses as $label => $response) {
      $result = CodeNavSearchfoxResult::newFromResponse($response, 'Foo');
      $this->assertEqual(
        array(),
        $result->getEntries(),
        pht('Malformed response "%s" should produce no entries.', $label));
    }
  }

  public function testDictionaryRoundTrip() {
    $result = $this->loadResult('nsinode', 'nsINode');
    $copy = CodeNavSearchfoxResult::newFromDictionary($result->toDictionary());

    $this->assertEqual($result->getEntries(), $copy->getEntries());
    $this->assertEqual($result->getIsIncomplete(), $copy->getIsIncomplete());
  }

  public function testSymbolBaseName() {
    $cases = array(
      'Init' => 'Init',
      'nsINode::nsINode' => 'nsINode',
      'mozilla::dom::Element::GetParent' => 'GetParent',
      'NimbusTestUtils.init' => 'init',
      '(anonymous)::Init' => 'Init',
    );

    foreach ($cases as $symbol => $expect) {
      $this->assertEqual(
        $expect,
        CodeNavSearchfoxResult::getSymbolBaseName($symbol),
        pht('Base name of "%s".', $symbol));
    }
  }


  public function testURIs() {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig('codenav.searchfox-url', 'https://sf.example/');

    $uris = new CodeNavSearchfoxURIs('firefox-main');

    $this->assertEqual(
      'https://sf.example/firefox-main/source/dom/base/nsINode.cpp#3998',
      $uris->getSourceURI('dom/base/nsINode.cpp', 3998));
    $this->assertEqual(
      'https://sf.example/firefox-main/source/a%20b/c%23d.cpp#1',
      $uris->getSourceURI('a b/c#d.cpp', 1),
      pht('Path segments are escaped, slashes are kept.'));
    $this->assertEqual(
      'https://sf.example/firefox-main/search?q=id%3AInit',
      $uris->getIdentifierSearchURI('Init'));
    $this->assertEqual(
      'https://sf.example/firefox-main/search?q=Init&redirect=false',
      $uris->getTextSearchURI('Init'));
    $this->assertEqual(
      'https://sf.example/firefox-main/search?q=id%3Adom%3A%3AElement'.
        '&redirect=false',
      $uris->getLookupURI('dom::Element'));
  }

  public function testTarget() {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig('codenav.searchfox-url', 'https://sf.example/');

    $target = id(new CodeNavSearchfoxTarget())
      ->setTree('firefox-main')
      ->setPath('dom/base/nsINode.cpp')
      ->setLine(3998);

    $this->assertEqual(
      'https://sf.example/firefox-main/source/dom/base/nsINode.cpp#3998',
      $target->getURI());
    $this->assertTrue($target->isExternal());
    $this->assertEqual(
      array(
        'type' => 'searchfox',
        'tree' => 'firefox-main',
        'path' => 'dom/base/nsINode.cpp',
        'line' => 3998,
      ),
      $target->toDictionary());
  }

  public function testMalformedEntriesInLists() {
    $response = array(
      'normal' => array(
        'Definitions (Foo)' => array(
          'not a file',
          array('path' => 'a.cpp', 'lines' => array('not a line')),
          array('path' => 'b.cpp', 'lines' => array(array('lno' => 7))),
        ),
      ),
    );

    $result = CodeNavSearchfoxResult::newFromResponse($response, 'Foo');
    $this->assertEqual(
      array('def Foo b.cpp:7 normal'),
      $this->summarize($result),
      pht('Malformed files and lines are skipped, the rest is kept.'));
  }

  private function newRevision($policy, array $diff_ids, $age) {
    return id(new DifferentialRevision())
      ->setViewPolicy($policy)
      ->setRepositoryPHID('PHID-REPO-mc')
      ->setDateCreated(PhabricatorTime::getNow() - $age)
      ->attachDiffIDs($diff_ids);
  }

  public function testPrivacy() {
    $old = phutil_units('30 days in seconds');

    $this->assertTrue(
      CodeNavPrivacy::canSendExternally(
        $this->newRevision(PhabricatorPolicies::POLICY_PUBLIC, array(1), $old)),
      pht('Public revisions may be sent.'));
    $this->assertTrue(
      CodeNavPrivacy::canSendExternally(
        $this->newRevision(PhabricatorPolicies::POLICY_USER, array(1), $old)),
      pht('Revisions all users can see may be sent.'));
    $this->assertFalse(
      CodeNavPrivacy::canSendExternally(
        $this->newRevision('PHID-PROJ-secure', array(1), $old)),
      pht('Revisions restricted to a project may not be sent.'));
    $this->assertFalse(
      CodeNavPrivacy::canSendExternally(
        $this->newRevision(PhabricatorPolicies::POLICY_USER, array(1), 0)),
      pht('A new revision may still become private, so it may not be sent.'));
    $this->assertTrue(
      CodeNavPrivacy::canSendExternally(
        $this->newRevision(PhabricatorPolicies::POLICY_USER, array(1, 2), 0)),
      pht('A new revision with a second diff stays public.'));

    $without_diffs = id(new DifferentialRevision())
      ->setViewPolicy(PhabricatorPolicies::POLICY_PUBLIC);
    $this->assertFalse(
      CodeNavPrivacy::canSendExternally($without_diffs),
      pht('Without diff IDs, the answer is no.'));
  }

  public function testClientRequiresPrivacyAndTree() {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig(
      'codenav.searchfox-trees',
      array('MOZILLACENTRAL' => 'firefox-main'));

    $viewer = new PhabricatorUser();
    $old = phutil_units('30 days in seconds');
    $public = $this->newRevision(
      PhabricatorPolicies::POLICY_USER,
      array(1),
      $old);
    $private = $this->newRevision('PHID-PROJ-secure', array(1), $old);

    $repository = id(new PhabricatorRepository())
      ->setPHID('PHID-REPO-mc')
      ->setCallsign('MOZILLACENTRAL');
    $other_repository = id(new PhabricatorRepository())
      ->setPHID('PHID-REPO-other')
      ->setCallsign('MOZILLACENTRAL');
    $unmapped = id(new PhabricatorRepository())
      ->setPHID('PHID-REPO-mc')
      ->setCallsign('OTHER');

    $searchfox = CodeNavSearchfox::newForRevision(
      $viewer,
      $public,
      $repository);
    $this->assertTrue((bool)$searchfox);
    $this->assertEqual('firefox-main', $searchfox->getTree());

    $this->assertEqual(
      null,
      CodeNavSearchfox::newForRevision($viewer, $private, $repository),
      pht('No client for private revisions.'));
    $this->assertEqual(
      null,
      CodeNavSearchfox::newForRevision($viewer, $public, $other_repository),
      pht('No client for a repository other than the revision\'s.'));
    $this->assertEqual(
      null,
      CodeNavSearchfox::newForRevision($viewer, $public, $unmapped),
      pht('No client for repositories Searchfox does not index.'));
    $this->assertEqual(
      null,
      CodeNavSearchfox::newForRevision($viewer, $public, null),
      pht('No client without a repository.'));
  }

  public function testGuardRemembersFailures() {
    $now = 1700000000;
    $time = PhabricatorTime::pushTime($now, 'UTC');

    $cache = new PhutilInRequestKeyValueCache();
    $guard = new CodeNavSearchfoxGuard($cache, 'firefox-main');
    $other_tree = new CodeNavSearchfoxGuard($cache, 'comm-central');

    $this->assertFalse($guard->hasRecentFailure('Init'));
    $guard->recordFailure('Init');
    $this->assertTrue($guard->hasRecentFailure('Init'));
    $this->assertFalse(
      $guard->hasRecentFailure('Element'),
      pht('Failures are remembered per name.'));
    $this->assertFalse(
      $other_tree->hasRecentFailure('Init'),
      pht('Failures are remembered per tree.'));
    $this->assertFalse(
      $guard->isBreakerOpen(),
      pht('One failure does not open the breaker.'));

    unset($time);
  }

  public function testGuardBreaker() {
    $start = 1700000000;
    $cache = new PhutilInRequestKeyValueCache();
    $guard = new CodeNavSearchfoxGuard($cache, 'firefox-main');

    // Failures spread over more than the window never open the breaker.
    $spacing = CodeNavSearchfoxGuard::BREAKER_WINDOW;
    for ($ii = 0; $ii < CodeNavSearchfoxGuard::BREAKER_FAILURES * 2; $ii++) {
      $time = PhabricatorTime::pushTime($start + $ii * $spacing, 'UTC');
      $guard->recordFailure('Name'.$ii);
      $this->assertFalse(
        $guard->isBreakerOpen(),
        pht('Spread-out failures keep the breaker closed.'));
      unset($time);
    }

    // Enough failures within the window open it.
    $now = $start + 100000;
    $time = PhabricatorTime::pushTime($now, 'UTC');
    for ($ii = 0; $ii < CodeNavSearchfoxGuard::BREAKER_FAILURES - 1; $ii++) {
      $guard->recordFailure('Burst'.$ii);
    }
    $this->assertFalse($guard->isBreakerOpen());
    $guard->recordFailure('Last');
    $this->assertTrue(
      $guard->isBreakerOpen(),
      pht('A burst of failures opens the breaker.'));
    unset($time);

    // It closes again after a while.
    $time = PhabricatorTime::pushTime(
      $now + CodeNavSearchfoxGuard::BREAKER_OPEN + 1,
      'UTC');
    $this->assertFalse(
      $guard->isBreakerOpen(),
      pht('The breaker closes after a while.'));
    unset($time);
  }

  public function testGuardIgnoresBadCacheData() {
    $cache = new PhutilInRequestKeyValueCache();
    $guard = new CodeNavSearchfoxGuard($cache, 'firefox-main');
    $cache->setKey(
      'codenav.searchfox.breaker:'.CodeNavSearchfoxGuard::CACHE_VERSION.
        ':firefox-main',
      'garbage');

    $this->assertFalse($guard->isBreakerOpen());
    $guard->recordFailure('Init');
    $this->assertFalse($guard->isBreakerOpen());
  }

  public function testSeparators() {
    $cases = array(
      'cpp' => '::',
      'rust' => '::',
      'js' => '.',
      'python' => '.',
      'jvm' => '.',
    );
    foreach ($cases as $language => $expect) {
      $this->assertEqual(
        $expect,
        CodeNavSearchfoxResult::getSeparatorForLanguage($language),
        pht('Separator of "%s".', $language));
    }
    $this->assertEqual(
      null,
      CodeNavSearchfoxResult::getSeparatorForLanguage(null));
  }

  public function testQualifier() {
    $cases = array(
      // Text before the identifier, language, expected qualifier.
      array('  RefPtr<dom::', 'cpp', 'dom'),
      array('mozilla::dom::', 'cpp', 'mozilla::dom'),
      array('x = ::mozilla :: dom :: ', 'cpp', 'mozilla::dom'),
      array('  foo->', 'cpp', null),
      array('  Foo<T>::', 'cpp', null),
      array('  return ', 'cpp', null),
      array('  crate::style::values::', 'rust', 'style::values'),
      array('  self::', 'rust', null),
      array('  this.', 'js', null),
      array('  foo.bar.', 'python', null),
      array('dom::', null, null),
    );

    foreach ($cases as $case) {
      list($before, $language, $expect) = $case;
      $this->assertEqual(
        $expect,
        CodeNavQualifier::getQualifier($before, $language),
        pht('Qualifier in "%s" (%s).', $before, phutil_var_export($language)));
    }

    $this->assertEqual(
      'dom::Element',
      CodeNavQualifier::getQualifiedName('Element', 'RefPtr<dom::', 'cpp'));
    $this->assertEqual(
      null,
      CodeNavQualifier::getQualifiedName('Element', 'RefPtr<', 'cpp'));
  }

  public function testQualifiedMatch() {
    $this->assertTrue(CodeNavSearchfoxResult::isQualifiedMatch(
      'mozilla::dom::Element', 'dom::Element', '::'));
    $this->assertTrue(CodeNavSearchfoxResult::isQualifiedMatch(
      'dom::Element', 'dom::Element', '::'));
    $this->assertFalse(
      CodeNavSearchfoxResult::isQualifiedMatch(
        'mozilla::xdom::Element', 'dom::Element', '::'),
      pht('Matches whole parts, not substrings.'));
    $this->assertTrue(CodeNavSearchfoxResult::isQualifiedMatch(
      'Foo.bar.init', 'bar.init', '.'));
    $this->assertFalse(
      CodeNavSearchfoxResult::isQualifiedMatch(
        'Foo.bar.init', 'bar.init', '::'),
      pht('The separator must match.'));
  }

  public function testCandidatesInLookupOrder() {
    // "Element*" in dom/svg/SVGContentUtils.cpp, inside a method of
    // mozilla::SVGContentUtils, after "using namespace mozilla::dom;": the
    // analyzer's candidates, without the bare name.
    $candidates = array(
      'mozilla::SVGContentUtils::Element',
      'mozilla::Element',
      'mozilla::dom::Element',
      'mozilla::dom::SVGPreserveAspectRatio_Binding::Element',
      'mozilla::gfx::Element',
    );

    // Searchfox stopped at its result limit before finding
    // mozilla::dom::Element, so every candidate is looked up.
    $bare = $this->loadResult('element', 'Element');
    $this->assertEqual(
      $candidates,
      CodeNavSearchfoxProvider::getQualifiedLookups(
        $bare->newFilteredByLanguage('cpp'),
        $candidates,
        'cpp'));

    $result = CodeNavSearchfoxResult::newMerged(
      array(
        $bare,
        $this->loadResult('mozilla-dom-element', 'Element'),
      ))
      ->newFilteredByLanguage('cpp');
    list($matching, $others) = CodeNavSearchfoxProvider::rankEntries(
      $result,
      $candidates,
      'cpp');
    $this->assertEqual(
      array('mozilla::dom::Element dom/base/Element.h:293'),
      $this->summarizeEntries($matching));
    $this->assertTrue((bool)$others);

    // Once the results have a match, only better candidates are looked up,
    // and none if the results are complete.
    $this->assertEqual(
      array('mozilla::SVGContentUtils::Element', 'mozilla::Element'),
      CodeNavSearchfoxProvider::getQualifiedLookups(
        $result,
        $candidates,
        'cpp'));
    $complete = CodeNavSearchfoxResult::newFromDictionary(
      array('isIncomplete' => false) + $result->toDictionary());
    $this->assertEqual(
      array(),
      CodeNavSearchfoxProvider::getQualifiedLookups(
        $complete,
        $candidates,
        'cpp'));

    // At most this many lookups.
    $many = array();
    for ($ii = 0; $ii < 20; $ii++) {
      $many[] = 'ns'.$ii.'::Element';
    }
    $this->assertEqual(
      CodeNavSearchfoxProvider::MAX_LOOKUPS,
      count(
        CodeNavSearchfoxProvider::getQualifiedLookups($bare, $many, 'cpp')));
  }

  public function testGroupingByQualifiedName() {
    // What the provider does for "dom::Element" in a C++ file: look up the
    // bare and the qualified name, merge, keep C++, put the match first.
    $result = CodeNavSearchfoxResult::newMerged(
      array(
        $this->loadResult('element', 'Element'),
        $this->loadResult('mozilla-dom-element', 'Element'),
      ))
      ->newFilteredByLanguage('cpp');

    list($matching, $others) = $result->partitionByQualifiedName(
      'dom::Element',
      '::');

    $this->assertEqual(
      array('mozilla::dom::Element dom/base/Element.h:293'),
      $this->summarizeEntries($matching));
    $this->assertTrue(
      (bool)$others,
      pht('Other symbols named Element are kept, after the match.'));
    foreach ($others as $entry) {
      $this->assertTrue(
        $entry['symbol'] !== 'mozilla::dom::Element',
        pht('The match is not repeated among the others.'));
    }

    $count = count($matching) + count($others);
    $this->assertEqual(
      count($result->getEntries()),
      $count,
      pht('Partitioning keeps every entry.'));
  }

  private function summarizeEntries(array $entries) {
    $summary = array();
    foreach ($entries as $entry) {
      $summary[] = $entry['symbol'].' '.$entry['path'].':'.$entry['line'];
    }
    return array_values(array_unique($summary));
  }

  public function testConfigValidation() {
    $options = new PhabricatorCodeNavConfigOptions();
    $by_key = mpull($options->getOptions(), null, 'getKey');

    $valid = array(
      'codenav.searchfox-url' => array(
        'https://searchfox.org',
        'https://sf.example/',
      ),
      'codenav.searchfox-timeout' => array(1, 5, 30),
    );
    foreach ($valid as $key => $values) {
      foreach ($values as $value) {
        $options->validateOption($by_key[$key], $value);
        $this->assertTrue(true);
      }
    }

    $invalid = array(
      'codenav.searchfox-url' => array(
        'http://searchfox.org',
        'searchfox.org',
        'javascript:alert(1)',
        '',
      ),
      'codenav.searchfox-timeout' => array(0, 31, '5'),
      'codenav.searchfox-trees' => array('x', array('A' => '')),
    );
    foreach ($invalid as $key => $values) {
      foreach ($values as $value) {
        $caught = null;
        try {
          $options->validateOption($by_key[$key], $value);
        } catch (PhabricatorConfigValidationException $ex) {
          $caught = $ex;
        }
        $this->assertTrue(
          (bool)$caught,
          pht(
            '%s should reject %s.',
            $key,
            phutil_var_export($value)));
      }
    }
  }
  public function testTreeForRepository() {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig(
      'codenav.searchfox-trees',
      array(
        'MOZILLACENTRAL' => 'firefox-main',
        'PHID-REPO-comm' => 'comm-central',
        'nss' => 'nss',
      ));

    $by_callsign = id(new PhabricatorRepository())
      ->setCallsign('MOZILLACENTRAL');
    $by_phid = id(new PhabricatorRepository())
      ->setPHID('PHID-REPO-comm');
    $by_slug = id(new PhabricatorRepository())
      ->setRepositorySlug('nss');
    $unknown = id(new PhabricatorRepository())
      ->setCallsign('OTHER');

    $this->assertEqual(
      'firefox-main',
      CodeNavSearchfox::getTreeForRepository($by_callsign));
    $this->assertEqual(
      'comm-central',
      CodeNavSearchfox::getTreeForRepository($by_phid));
    $this->assertEqual(
      'nss',
      CodeNavSearchfox::getTreeForRepository($by_slug));
    $this->assertEqual(
      null,
      CodeNavSearchfox::getTreeForRepository($unknown));
    $this->assertEqual(
      null,
      CodeNavSearchfox::getTreeForRepository(null),
      pht('Revisions without a repository have no tree.'));
  }

  public function testValidNames() {
    $valid = array('Init', 'nsINode', '_private', 'mFoo_2', '$jq', 'a');
    foreach ($valid as $name) {
      $this->assertTrue(
        CodeNavContext::isValidName($name),
        pht('"%s" is a valid name.', $name));
    }

    $invalid = array(
      '',
      '2fast',
      'foo bar',
      'Foo::Bar',
      'a.b',
      '@decorator',
      str_repeat('a', 201),
      null,
      array('Init'),
    );
    foreach ($invalid as $name) {
      $this->assertFalse(
        CodeNavContext::isValidName($name),
        pht('"%s" is not a valid name.', phutil_var_export($name)));
    }
  }
}
