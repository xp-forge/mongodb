<?php namespace com\mongodb\io;

use com\mongodb\{Authentication, NoSuitableCandidate, CannotConnect, Error, Options};
use io\OperationFailed;
use lang\{IllegalStateException, IllegalArgumentException, Throwable};
use peer\{ConnectException, Socket, SocketException, ProtocolException};
use util\Objects;

/**
 * MongoDB Wire Protocol 
 *
 * @see   https://docs.mongodb.com/manual/reference/mongodb-wire-protocol/
 * @test  com.mongodb.unittest.ReplicaSetTest
 */
class Protocol {
  private $options;
  private $direct= null;
  protected $auth= null;
  protected $conn= [];
  public $nodes= null;
  public $readPreference;
  public $socketCheckInterval= 5;

  /**
   * Creates a new protocol instance
   *
   * @see    https://docs.mongodb.com/manual/reference/connection-string/
   * @see    https://www.mongodb.com/developer/article/srv-connection-strings/
   * @param  string|com.mongodb.io.Connection[] $arg Either a connection string or connections
   * @param  [:string] $options
   * @param  com.mongodb.io.BSON $bson
   * @param  com.mongodb.io.DNS $dns
   * @throws lang.IllegalArgumentException
   */
  public function __construct($arg, $options= [], $bson= null, $dns= null) {
    $bson ?? $bson= new BSON();

    if (is_array($arg)) {
      $nodes= '';
      foreach ($arg as $conn) {
        $nodes.= ','.$conn->address();
        $this->conn[$conn->address()]= $conn;
      }
      $this->options= ['scheme' => 'mongodb', 'nodes' => substr($nodes, 1)] + $options;
    } else if (preg_match('/([^:]+):\/\/(([^:]+):([^@]+)@)?([^\/?]+)(\/[^?]*)?(\?(.+))?/', $arg, $m)) {
      $this->options= ['scheme' => $m[1], 'nodes' => $m[5]] + $options + ['params' => []];
      '' === $m[3] || $this->options['user']= urldecode($m[3]);
      '' === $m[4] || $this->options['pass']= urldecode($m[4]);
      '' === ($m[6] ?? '') || $this->options['path']= $m[6];

      // Handle MongoDB Seed Lists
      $p= $m[8] ?? '';
      if ('mongodb+srv' === $m[1]) {
        $dns??= new DNS();

        try {
          foreach ($dns->members($m[5]) as $host => $port) {
            $conn= new Connection($host, $port, $bson);
            $this->conn[$conn->address()]= $conn;
          }
          foreach ($dns->params($m[5]) as $param) {
            $p.= '&'.$param;
          }
        } catch (OperationFailed $e) {
          throw new CannotConnect(231, 'DNSProtocolError', 'DNS lookup failed for '.$m[5], $e);
        }

        if (empty($this->conn)) {
          throw new CannotConnect(230, 'DNSHostNotFound', 'DNS does not contain MongoDB SRV records for '.$m[5]);
        }

        // As per spec: Use of the +srv connection string modifier automatically sets the tls
        // (or the equivalent ssl) option to true for the connection
        if (null === ($this->options['params']['ssl'] ?? $this->options['params']['tls'] ?? null)) {
          $this->options['params']['ssl']= 'true';
        }
      } else {
        foreach (explode(',', $m[5]) as $authority) {
          $conn= new Connection($authority, null, $bson);
          $this->conn[$conn->address()]= $conn;
        }
      }

      if ('' !== $p) {
        // Keep repeated tag sets in order, including a trailing empty set.
        parse_str(preg_replace('/(^|&)readPreferenceTags=/i', '$1readPreferenceTags[]=', $p), $params);
        $this->options['params']+= $params;
      }
    } else {
      throw new IllegalArgumentException(sprintf(
        'Expected a connection string or connections, have %s',
        Objects::stringOf($arg)
      ));
    }

    $tags= [];
    foreach ((array)($this->options['params']['readPreferenceTags'] ?? []) as $value) {
      $set= [];
      if ('' !== $value) {
        foreach (explode(',', $value) as $pair) {
          $pos= strpos($pair, ':');
          if (false === $pos || 0 === $pos) throw new IllegalArgumentException('Expected name:value in readPreferenceTags');
          $set[substr($pair, 0, $pos)]= substr($pair, $pos + 1);
        }
      }
      $tags[]= $set;
    }
    $this->readPreference= Options::preference($this->options['params']['readPreference'] ?? 'primary', $tags);

    // Check if an authentication mechanism was explicitely selected
    if ($mechanism= $this->options['params']['authMechanism'] ?? null) {
      $this->auth= Authentication::mechanism($mechanism);
    }
  }

  /** @return [:var] */
  public function options() { return $this->options; }

  /** @return [:com.mongodb.io.Connection] */
  public function connections() { return $this->conn; }

  /** Returns connection string */
  public function dsn(bool $password= false): string {
    $uri= $this->options['scheme'].'://';
    if (isset($this->options['user'])) {
      $secret= ($password ? $this->options['pass'] : str_repeat('*', strlen($this->options['pass'])));
      $uri.= $this->options['user'].':'.$secret.'@';
    }
    $uri.= $this->options['nodes'];

    $p= ltrim($this->options['path'] ?? '', '/');
    $query= $p ? '&authSource='.$p : '';

    foreach ($this->options['params'] as $key => $value) {
      if ('readPreferenceTags' === $key) {
        foreach ((array)$value as $set) {
          $query.= '&'.$key.'='.strtr(rawurlencode($set), ['%3A' => ':', '%2C' => ',']);
        }
      } else {
        $query.= '&'.$key.'='.$value;
      }
    }
    $query && $uri.= '?'.substr($query, 1);

    return $uri;
  }

  /**
   * Connect (and authenticate, if credentials are present)
   *
   * @return self
   * @throws com.mongodb.Error
   */
  public function connect() {
    $this->nodes || $this->establish(array_keys($this->conn), 'initial connect');
    return $this;
  }

  /**
   * Returns candidates for connecting to based on a given read preference.
   *
   * @see    https://github.com/mongodb/specifications/blob/master/source/server-selection/server-selection.rst#read-preference
   * @see    https://docs.mongodb.com/manual/core/read-preference-mechanics/
   * @param  [:var] $rp
   * @return string[]
   * @throws lang.IllegalArgumentException
   */
  public function candidates($rp) {
    if (null !== $this->direct && in_array($rp['mode'], ['primary', 'secondary', 'primaryPreferred', 'secondaryPreferred', 'nearest'], true)) {
      return $this->direct;
    }

    $primary= (array)$this->nodes['primary'];
    if ('primary' === $rp['mode']) {
      return $primary;
    } else if ('secondary' === $rp['mode']) {
      return $this->nodes['secondary'];
    } else if ('primaryPreferred' === $rp['mode']) {
      return array_merge($primary, $this->nodes['secondary']);
    } else if ('secondaryPreferred' === $rp['mode']) {
      return array_merge($this->nodes['secondary'], $primary);
    } else if ('nearest' === $rp['mode']) {  // Prefer to stay on already open connections
      $connected= null;
      foreach ($this->conn as $id => $conn) {
        if (null === $conn->server) continue;
        $connected= $id;
        break;
      }
      return array_unique(array_merge(
        (array)$connected,
        $primary,
        $this->nodes['secondary']
      ));
    }

    throw new IllegalArgumentException('Unknown read preference '.Objects::stringOf($rp));
  }

  /**
   * Refresh view of cluster with provided information by server
   *
   * @param  [:var] $server
   * @param  ?string $address
   * @return void
   */
  public function useCluster($server, $address= null) {
    $kind= $server['$kind'] ?? null;
    $me= $server['me'] ?? $address ?? $this->nodes['primary'] ?? key($this->conn);
    // Remember routing across disconnects. Mongos applies the tags itself.
    if (Connection::Mongos === $kind || Connection::Standalone === $kind) {
      $this->direct= Connection::Mongos === $kind ? array_keys([$me => true] + $this->conn) : [$me];
      $this->nodes= ['primary' => $me, 'secondary' => []];
      return;
    }

    $this->direct= null;
    $primary= $server['primary'] ?? (Connection::RSPrimary === $kind ? $me : null);
    $this->nodes= ['primary' => $primary, 'secondary' => []];
    foreach ($server['hosts'] ?? (Connection::RSSecondary === $kind ? [$me] : []) as $host) {
      if ($primary !== $host) $this->nodes['secondary'][]= $host;
    }
    shuffle($this->nodes['secondary']);
  }

  /** Rank a member by the first tag set it satisfies, after its hello reply. */
  private function rank($conn, $rp) {
    $server= $conn->server;
    $kind= $server['$kind'];
    if (Connection::RSPrimary !== $kind && Connection::RSSecondary !== $kind) return null;

    // Another member may have reported a new primary since this connection opened.
    if (($server['me'] ?? $conn->address()) === $this->nodes['primary']) {
      if ('primaryPreferred' === $rp['mode']) return 0;
      if ('secondaryPreferred' === $rp['mode']) return sizeof($rp['tags']);
      if ('nearest' !== $rp['mode']) return null;
    }

    $tags= (array)($server['tags'] ?? []);
    foreach ($rp['tags'] as $i => $set) {
      foreach ($set as $key => $value) {
        if (($tags[$key] ?? null) !== $value) continue 2;
      }
      return $i;
    }
    return null;
  }

  /**
   * Establish a connection for a list of given candidates
   *
   * @param  string[] $candidates
   * @param  string $intent
   * @param  [:var] $rp
   * @return com.mongodb.io.Connection
   * @throws com.mongodb.NoSuitableCandidate
   */
  public function establish($candidates, $intent, $rp= []) {
    $time= time();
    $cause= null;
    $best= null;
    $priority= PHP_INT_MAX;
    foreach ($candidates as $candidate) {
      // A hello response can list members outside the configured connections.
      if (!isset($this->conn[$candidate])) continue;
      try {
        $conn= $this->conn[$candidate];

        // Refresh view into cluster every time we succesfully connect to a node. For sockets that
        // have not been used for socketCheckInterval, issue the ping command to check liveness.
        if (null === $conn->server) {
          connect: $me= $conn->establish($this->options, $this->auth)['me'] ?? $candidate;
          if ($candidate !== $me) {
            unset($this->conn[$candidate]);
            $this->conn[$me]= $conn;
          }
          $this->useCluster($conn->server, $me);
        } else if ($time - $conn->lastUsed >= $this->socketCheckInterval) {
          try {
            $conn->timeout(1)->send(Connection::OP_MSG, "\x00\x00\x00\x00\x00", ['ping' => 1, '$db' => 'admin']);
          } catch (SocketException $e) {
            $conn->close();
            goto connect;
          }

          // Reset timeout to defaults after ping
          $conn->timeout(($this->options['params']['socketTimeoutMS'] ?? Connection::READ_TIMEOUT) / 1000);
        }

        if (empty($rp['tags']) || null !== $this->direct) return $conn;
        $rank= $this->rank($conn, $rp);
        if (null === $rank) continue;
        $nearest= 'nearest' === $rp['mode'];
        if (0 === $rank && !$nearest) return $conn;

        // Prefer the earliest matching tag set. Only compare RTT within that set.
        if ($rank < $priority || ($nearest && $rank === $priority && $conn->roundTripTime < $best->roundTripTime)) {
          $best= $conn;
          $priority= $rank;
        }
      } catch (SocketException $e) {
        $conn->close();
        $cause ? $cause->setCause($e) : $cause= $e;
      }
    }

    if (null !== $best) return $best;
    throw new NoSuitableCandidate($intent, $candidates, $cause);
  }

  /**
   * Perform a read operation, which selecting a suitable node based on the
   * `readPreference` serting.
   *
   * @param  com.mongodb.Options[] $options
   * @param  [:var] $sections
   * @return var
   * @throws com.mongodb.Error
   */
  public function read(array $options, $sections) {
    $this->nodes || $this->connect();
    foreach ($options as $option) {
      $sections+= $option->send($this);
    }

    $rp= $sections['$readPreference'] ?? $this->readPreference;
    unset($sections['$readPreference']);
    $retry= 'true' === ($this->options['params']['retryReads'] ?? 'true');
    try {
      retry: $conn= $this->establish($this->candidates($rp), 'reading with '.$rp['mode'], $rp);
      $r= $conn->send(Connection::OP_MSG, "\x00\x00\x00\x00\x00", $sections, $rp);
      if (1 === (int)$r['body']['ok']) return $r;
    } catch (ProtocolException $e) {
      if (!$retry) throw Error::protocol($conn, $e, !$retry);

      $conn->close();
      $retry= false;
      goto retry;
    }

    throw Error::newInstance($r['body'], !$retry);
  }

  /**
   * Perform a write operation, which always uses the primary node.
   *
   * @param  com.mongodb.Options[] $options
   * @param  [:var] $sections
   * @return var
   * @throws com.mongodb.Error
   * @see    https://github.com/mongodb/mongo/blob/master/src/mongo/base/error_codes.yml
   */
  public function write(array $options, $sections) {
    $this->nodes || $this->connect();
    foreach ($options as $option) {
      $sections+= $option->send($this);
    }

    $rp= $sections['$readPreference'] ?? $this->readPreference;
    if (isset($rp['tags'])) $rp= ['mode' => 'primary'];
    unset($sections['$readPreference']);
    $retry= 'true' === ($this->options['params']['retryWrites'] ?? 'true');
    try {
      retry: $conn= $this->establish((array)$this->nodes['primary'], 'writing');
      $r= $conn->send(Connection::OP_MSG, "\x00\x00\x00\x00\x00", $sections, $rp);
      if (1 === (int)$r['body']['ok']) return $r;

      // Check for "NotWritablePrimary" error, which indicates our view of the cluster
      // may be outdated, see https://github.com/xp-forge/mongodb/issues/43. Refresh
      // view using the "hello" command, then retry the command once.
      if ($retry && isset(Error::NOT_PRIMARY[$r['body']['code']])) {
        $this->useCluster($conn->hello());
        $retry= false;
        goto retry;
      }
    } catch (ProtocolException $e) {
      if (!$retry) throw Error::protocol($conn, $e, !$retry);

      $conn->close();
      $retry= false;
      goto retry;
    }

    throw Error::newInstance($r['body'], !$retry);
  }

  /** @return void */
  public function close() {
    foreach ($this->conn as $conn) { 
      $conn->close();
    }
    $this->nodes= null;
    $this->direct= null;
  }
}
