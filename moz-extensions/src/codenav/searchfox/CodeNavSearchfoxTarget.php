<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A line of a file in a Searchfox tree.
 */
final class CodeNavSearchfoxTarget extends CodeNavTarget {

  private $tree;
  private $path;
  private $line;

  public function setTree($tree) {
    $this->tree = $tree;
    return $this;
  }

  public function getTree() {
    return $this->tree;
  }

  public function setPath($path) {
    $this->path = $path;
    return $this;
  }

  public function getPath() {
    return $this->path;
  }

  public function setLine($line) {
    $this->line = (int)$line;
    return $this;
  }

  public function getLine() {
    return $this->line;
  }

  public function getURI() {
    return id(new CodeNavSearchfoxURIs($this->tree))
      ->getSourceURI($this->path, $this->line);
  }

  public function toDictionary() {
    return array(
      'type' => 'searchfox',
      'tree' => $this->tree,
      'path' => $this->path,
      'line' => $this->line,
    );
  }

  public function isExternal() {
    return true;
  }
}
