<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Decides whether anything from a revision, e.g. the identifiers in its
 * diff, may be sent to a service outside Phabricator such as Searchfox.
 *
 * Every client of an external service checks this before sending anything,
 * so no code path can leak the names in a security fix. When in doubt, the
 * answer is no.
 */
final class CodeNavPrivacy extends Phobject {

  /**
   * @param DifferentialRevision $revision Loaded with needDiffIDs(true).
   *   Without the diff IDs, the answer is no.
   */
  public static function canSendExternally(DifferentialRevision $revision) {
    $is_public = in_array(
      $revision->getViewPolicy(),
      array(
        PhabricatorPolicies::POLICY_PUBLIC,
        PhabricatorPolicies::POLICY_USER,
      ),
      true);
    if (!$is_public) {
      return false;
    }

    // A new security revision is public until phab-bot restricts it.
    try {
      return !ReviewHelperService::hasPotentialPendingVisibility($revision);
    } catch (PhabricatorDataNotAttachedException $ex) {
      return false;
    }
  }
}
