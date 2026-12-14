<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Rate limit for Searchfox lookups a user's clicks make the server send.
 *
 * Only lookups that miss the cache count. The limit is far above what
 * reading diffs needs, and keeps the server from being used to query
 * Searchfox in bulk.
 */
final class CodeNavSearchfoxLookupAction extends PhabricatorSystemAction {

  const TYPECONST = 'codenav.searchfox';

  public function getScoreThreshold() {
    return 600 / phutil_units('1 hour in seconds');
  }

  public function getLimitExplanation() {
    return pht('You are looking up too many identifiers on Searchfox.');
  }
}
