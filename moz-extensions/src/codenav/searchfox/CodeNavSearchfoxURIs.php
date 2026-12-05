<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Builds links into one Searchfox tree. Building a link sends nothing to
 * Searchfox; see @{class:CodeNavSearchfox} for lookups.
 */
final class CodeNavSearchfoxURIs extends Phobject {

  private $tree;

  public function __construct($tree) {
    $this->tree = $tree;
  }

  public function getTree() {
    return $this->tree;
  }

  public function getSourceURI($path, $line) {
    $segments = array();
    foreach (explode('/', $path) as $segment) {
      $segments[] = rawurlencode($segment);
    }

    return $this->getTreeURI('source/'.implode('/', $segments)).'#'.$line;
  }

  /**
   * Searchfox's identifier search, which jumps straight to the definition
   * when there is exactly one.
   */
  public function getIdentifierSearchURI($name) {
    return $this->getTreeURI('search?q='.rawurlencode('id:'.$name));
  }

  public function getTextSearchURI($name) {
    return $this->getTreeURI(
      'search?q='.rawurlencode($name).'&redirect=false');
  }

  /**
   * The JSON results of an identifier search, used for lookups.
   */
  public function getLookupURI($name) {
    return $this->getTreeURI(
      'search?q='.rawurlencode('id:'.$name).'&redirect=false');
  }

  private function getTreeURI($rest) {
    $base = rtrim(PhabricatorEnv::getEnvConfig('codenav.searchfox-url'), '/');
    return $base.'/'.rawurlencode($this->tree).'/'.$rest;
  }
}
