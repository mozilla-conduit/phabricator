<?php
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at http://mozilla.org/MPL/2.0/.

/**
 * A validator that answers for BMO, and counts the requests it would make.
 */
final class DifferentialBugzillaBugIDTestValidator
  extends DifferentialBugzillaBugIDValidator {

  private static $requests = array();
  private static $statusCode = 200;
  private static $body = '{"result": "1"}';

  public static function setResponse($status_code, $body) {
    self::$statusCode = $status_code;
    self::$body = $body;
  }

  public static function takeRequests() {
    $requests = self::$requests;
    self::$requests = array();
    return $requests;
  }

  protected static function requestBugCheck($bug_id, $user_bmo_id) {
    self::$requests[] = array($bug_id, $user_bmo_id);

    return array(
      new HTTPFutureHTTPResponseStatus(self::$statusCode, self::$body, array()),
      self::$body,
    );
  }

}
