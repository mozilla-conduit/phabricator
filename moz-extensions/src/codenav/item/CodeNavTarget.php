<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A place in code that a popover item points to, e.g. a line in a diff or a
 * line in Searchfox. Items link to its URI, and also carry its dictionary,
 * so the browser can tell what the link points to, e.g. to show the code
 * inline instead of following the link.
 *
 * The dictionary is a description, not a capability. Anything that accepts
 * one back from the browser must treat it as untrusted input: reload the
 * revision, diff and changeset it names with the viewer's permissions, check
 * that they belong together, and for Searchfox targets apply the privacy
 * check that decides whether a revision may be sent to Searchfox again.
 * Never read code or query anything based on the dictionary alone.
 */
abstract class CodeNavTarget extends Phobject {

  /**
   * Where a link to the target goes.
   */
  abstract public function getURI();

  /**
   * What the target is, as plain data. Always has a "type" key, e.g. "diff"
   * or "searchfox".
   *
   * @return dict<string, wild>
   */
  abstract public function toDictionary();

  /**
   * Whether the target is on another site, so links to it open in a new
   * window.
   */
  public function isExternal() {
    return false;
  }

  /**
   * Read a target dictionary the browser sent back. Only checks that the
   * dictionary is well-formed; see the class documentation for what the
   * caller must check before using it.
   *
   * @param wild $dictionary
   * @return CodeNavTarget|null Null if the dictionary isn't a valid target
   *   of a type that can be read back. Only diff targets can.
   */
  public static function newFromDictionary($dictionary) {
    if (!is_array($dictionary)) {
      return null;
    }

    switch (idx($dictionary, 'type')) {
      case 'diff':
        return CodeNavDiffTarget::newFromDictionary($dictionary);
    }

    return null;
  }

  /**
   * A positive integer from a dictionary, or null.
   */
  final protected static function readID(array $dictionary, $key) {
    $value = idx($dictionary, $key);
    if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}\z/', $value)) {
      $value = (int)$value;
    }
    if (!is_int($value) || $value < 1) {
      return null;
    }
    return $value;
  }
}
