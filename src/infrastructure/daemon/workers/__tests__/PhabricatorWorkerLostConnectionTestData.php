<?php

/**
 * Task data that loses the connection of the query that writes it.
 */
final class PhabricatorWorkerLostConnectionTestData
  extends Phobject
  implements JsonSerializable {

  private $conn;

  public function __construct(AphrontDatabaseConnection $conn) {
    $this->conn = $conn;
  }

  #[\ReturnTypeWillChange]
  public function jsonSerialize() {
    $this->conn->simulateErrorOnNextQuery(2006);
    return array();
  }

}
