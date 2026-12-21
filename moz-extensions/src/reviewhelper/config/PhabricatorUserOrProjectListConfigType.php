<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Config type with a searchable selector for users and projects.
 */
final class PhabricatorUserOrProjectListConfigType
extends PhabricatorPHIDListConfigType {

  protected function getControlLabel(): string {
    return pht('Users and Projects');
  }

  protected function newDatasource(): PhabricatorTypeaheadDatasource {
    return new PhabricatorProjectOrUserDatasource();
  }

}
