<?php
$host = '0.0.0.0';
$port = 8081;

$server = stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if (!$server) {
    die("WebSocket error: $errstr ($errno)\n");
}
echo "WebSocket server listening on ws://localhost:{$port}\n";

$clients = [];
while (true) {
    $read = array_merge([$server], $clients);
    $write = null;
    $except = null;
    stream_select($read, $write, $except, null);

    foreach ($read as $sock) {
        if ($sock === $server) {
            $conn = stream_socket_accept($server);
            $request = fread($conn, 4096);
            if (preg_match("/Sec-WebSocket-Key: (.*)\r\n/", $request, $matches)) {
                $key = base64_encode(pack('H*', sha1(trim($matches[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11')));
                $headers = "HTTP/1.1 101 Switching Protocols\r\n"
                         . "Upgrade: websocket\r\n"
                         . "Connection: Upgrade\r\n"
                         . "Sec-WebSocket-Accept: $key\r\n\r\n";
                fwrite($conn, $headers);
                $clients[(int)$conn] = $conn;
            }
        } else {
            $data = fread($sock, 4096);
            if ($data === '' || $data === false) {
                unset($clients[(int)$sock]);
                @fclose($sock);
            } else {
                foreach ($clients as $client) {
                    if ($client !== $sock) {
                        @fwrite($client, $data);
                    }
                }
            }
        }
    }
}
