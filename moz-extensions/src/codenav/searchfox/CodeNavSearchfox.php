<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Looks up identifiers on Searchfox.
 *
 * Browsers can't query Searchfox from Phabricator pages, because Searchfox
 * sends no CORS headers, so lookups go through the server and are cached.
 *
 * A client can only be created for a revision that may be shown to the
 * outside world (see @{class:CodeNavPrivacy}), so no code path can send the
 * identifiers of a private revision to Searchfox.
 */
final class CodeNavSearchfox extends Phobject {

  const CACHE_VERSION = 3;
  const CACHE_TTL = 3600;

  private $viewer;
  private $uris;
  private $guard;

  private function __construct() {}

  /**
   * @param PhabricatorUser $viewer The user whose click causes the lookups,
   *   for rate limiting.
   * @param DifferentialRevision $revision Loaded with needDiffIDs(true).
   * @param PhabricatorRepository|null $repository The revision's repository.
   * @return CodeNavSearchfox|null Null if the revision's identifiers must not
   *   be sent to Searchfox, or Searchfox doesn't index its repository.
   */
  public static function newForRevision(
    PhabricatorUser $viewer,
    DifferentialRevision $revision,
    ?PhabricatorRepository $repository
  ) {
    if (!CodeNavPrivacy::canSendExternally($revision)) {
      return null;
    }

    // The tree must be the one of the revision's own repository.
    if (!$repository ||
        $repository->getPHID() !== $revision->getRepositoryPHID()) {
      return null;
    }

    $tree = self::getTreeForRepository($repository);
    if ($tree === null) {
      return null;
    }

    $searchfox = new self();
    $searchfox->viewer = $viewer;
    $searchfox->uris = new CodeNavSearchfoxURIs($tree);
    $searchfox->guard = CodeNavSearchfoxGuard::newForTree($tree);
    return $searchfox;
  }

  /**
   * Map a repository to its Searchfox tree, e.g. "firefox-main".
   *
   * @return string|null The tree, or null if Searchfox doesn't index the
   *   repository.
   */
  public static function getTreeForRepository(
    ?PhabricatorRepository $repository
  ) {
    if (!$repository) {
      return null;
    }

    $trees = PhabricatorEnv::getEnvConfig('codenav.searchfox-trees');
    if (!is_array($trees)) {
      return null;
    }

    $keys = array(
      $repository->getPHID(),
      $repository->getCallsign(),
      $repository->getRepositorySlug(),
    );
    foreach ($keys as $key) {
      if (phutil_nonempty_string($key) && isset($trees[$key])) {
        return $trees[$key];
      }
    }

    return null;
  }

  public function getTree() {
    return $this->uris->getTree();
  }

  public function getURIs() {
    return $this->uris;
  }

  /**
   * Look up several identifiers at once. They may be qualified, e.g.
   * "mozilla::dom::Element", which Searchfox matches as a suffix of the full
   * name.
   *
   * Lookups that failed recently, and all lookups while Searchfox is failing
   * (see @{class:CodeNavSearchfoxGuard}), fail without asking Searchfox.
   *
   * @param list<string> $names
   * @return map<string, CodeNavSearchfoxResult|Exception> Results by name.
   * @throws PhabricatorSystemActionRateLimitException If the viewer looked up
   *   too many identifiers recently.
   */
  public function lookupIdentifiers(array $names) {
    $cache = PhabricatorCaches::getMutableStructureCache();

    $keys = array();
    foreach ($names as $name) {
      $keys[$name] = implode(
        ':',
        array(
          'codenav.searchfox',
          self::CACHE_VERSION,
          $this->getTree(),
          $name,
        ));
    }
    $cached = $cache->getKeys($keys);

    $is_open = $this->guard->isBreakerOpen();

    $results = array();
    $pending = array();
    foreach ($names as $name) {
      $value = idx($cached, $keys[$name]);
      if (is_array($value)) {
        $results[$name] = CodeNavSearchfoxResult::newFromDictionary($value);
      } else if ($is_open) {
        $results[$name] = new CodeNavSearchfoxUnavailableException(
          pht('Searchfox is skipped after repeated failures.'));
      } else if ($this->guard->hasRecentFailure($name)) {
        $results[$name] = new CodeNavSearchfoxUnavailableException(
          pht('The lookup of "%s" failed recently.', $name));
      } else {
        $pending[] = $name;
      }
    }

    if ($pending) {
      PhabricatorSystemActionEngine::willTakeAction(
        array($this->viewer->getPHID()),
        new CodeNavSearchfoxLookupAction(),
        count($pending));

      $timeout = PhabricatorEnv::getEnvConfig('codenav.searchfox-timeout');
      $futures = array();
      foreach ($pending as $name) {
        $futures[$name] = id(new HTTPSFuture($this->uris->getLookupURI($name)))
          ->setMethod('GET')
          ->addHeader('Accept', 'application/json')
          ->setTimeout($timeout);
      }

      $writes = array();
      foreach (new FutureIterator($futures) as $name => $future) {
        try {
          list($body) = $future->resolvex();
          $result = CodeNavSearchfoxResult::newFromResponse(
            phutil_json_decode($body),
            CodeNavSearchfoxResult::getSymbolBaseName($name));
          $results[$name] = $result;
          $writes[$keys[$name]] = $result->toDictionary();
        } catch (Exception $ex) {
          $this->guard->recordFailure($name);
          $results[$name] = $ex;
        }
      }

      if ($writes) {
        $cache->setKeys($writes, self::CACHE_TTL);
      }
    }

    return array_select_keys($results, $names);
  }
}
