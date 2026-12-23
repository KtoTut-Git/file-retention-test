<?php

namespace App\Messaging;

use PhpAmqpLib\Connection\AMQPStreamConnection;

class RabbitMqConnectionFactory
{
    public function make(): AMQPStreamConnection
    {
        $c = config('rabbitmq');

        return new AMQPStreamConnection(
            $c['host'], $c['port'], $c['user'], $c['password'], $c['vhost'],
            false, 'AMQPLAIN', null, 'en_US',
            $c['connection_timeout'], $c['read_write_timeout'],
        );
    }
}
