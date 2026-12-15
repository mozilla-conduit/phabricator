<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * Config type with a searchable user selector.
 */
final class PhabricatorUserListConfigType
extends PhabricatorPHIDListConfigType {

  protected function getControlLabel(): string {
    return pht('Users');
  }

  protected function newDatasource(): PhabricatorTypeaheadDatasource {
    return new PhabricatorPeopleDatasource();
  }

}
