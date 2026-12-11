<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Keeps a slow or failing Searchfox from tying up web requests.
 *
 * Two mechanisms, both kept in a cache shared by all web servers:
 *
 *   - A failed lookup of a name is remembered for a short time, so clicking
 *     the same identifier again doesn't wait for another timeout.
 *   - A circuit breaker: after several failures of any lookups in a short
 *     window, Searchfox is skipped entirely for a while.
 *
 * Updates aren't atomic. Two servers failing at once may lose one failure
 * from the count, which only delays opening the breaker slightly.
 */
final class CodeNavSearchfoxGuard extends Phobject {

  const CACHE_VERSION = 1;

  // How long a failed lookup of one name is remembered.
  const FAILURE_TTL = 60;

  // This many failures within the window open the breaker...
  const BREAKER_FAILURES = 5;
  const BREAKER_WINDOW = 60;

  // ...for this long.
  const BREAKER_OPEN = 120;

  private $cache;
  private $tree;

  public function __construct(PhutilKeyValueCache $cache, $tree) {
    $this->cache = $cache;
    $this->tree = $tree;
  }

  public static function newForTree($tree) {
    return new self(PhabricatorCaches::getMutableStructureCache(), $tree);
  }

  /**
   * Whether Searchfox is being skipped because of recent failures.
   */
  public function isBreakerOpen() {
    $state = $this->readBreaker();
    return ($state['openUntil'] > PhabricatorTime::getNow());
  }

  /**
   * Whether a lookup of this name failed recently.
   */
  public function hasRecentFailure($name) {
    return (bool)$this->cache->getKey($this->getFailureKey($name));
  }

  public function recordFailure($name) {
    $now = PhabricatorTime::getNow();

    $this->cache->setKey($this->getFailureKey($name), true, self::FAILURE_TTL);

    $state = $this->readBreaker();
    $failures = array();
    foreach ($state['failures'] as $epoch) {
      if ($epoch > $now - self::BREAKER_WINDOW) {
        $failures[] = $epoch;
      }
    }
    $failures[] = $now;

    if (count($failures) >= self::BREAKER_FAILURES) {
      $state = array(
        'failures' => array(),
        'openUntil' => $now + self::BREAKER_OPEN,
      );
    } else {
      $state['failures'] = $failures;
    }

    $this->writeBreaker($state);
  }

  private function readBreaker() {
    $state = $this->cache->getKey($this->getBreakerKey());
    if (!is_array($state)) {
      $state = array();
    }

    $failures = idx($state, 'failures');
    if (!is_array($failures)) {
      $failures = array();
    }

    return array(
      'failures' => array_values(array_filter($failures, 'is_int')),
      'openUntil' => (int)idx($state, 'openUntil', 0),
    );
  }

  private function writeBreaker(array $state) {
    $ttl = max(self::BREAKER_WINDOW, self::BREAKER_OPEN);
    $this->cache->setKey($this->getBreakerKey(), $state, $ttl);
  }

  private function getFailureKey($name) {
    return implode(
      ':',
      array(
        'codenav.searchfox.failure',
        self::CACHE_VERSION,
        $this->tree,
        $name,
      ));
  }

  private function getBreakerKey() {
    return implode(
      ':',
      array(
        'codenav.searchfox.breaker',
        self::CACHE_VERSION,
        $this->tree,
      ));
  }
}
