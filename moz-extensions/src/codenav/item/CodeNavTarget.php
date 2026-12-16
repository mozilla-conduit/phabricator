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
}
