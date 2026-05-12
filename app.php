<?php

// Importa a classe que cria o servidor Ratchet.
use Ratchet\Server\IoServer;
// Importa a camada HTTP usada antes do WebSocket.
use Ratchet\Http\HttpServer;
// Importa a camada WebSocket.
use Ratchet\WebSocket\WsServer;
// Importa a nossa classe Socket, que tem a logica do jogo.
use MyApp\Socket;

// Carrega as dependencias instaladas pelo Composer.
require dirname(__FILE__) . '/vendor/autoload.php';

// Cria o servidor WebSocket.
$server = IoServer::factory(
    // O HttpServer aceita a ligacao HTTP inicial.
    new HttpServer(
        // O WsServer transforma a ligacao HTTP numa ligacao WebSocket.
        new WsServer(
            // A classe Socket trata entradas, saidas, mensagens e erros.
            new Socket()
        )
    ),
    // Porta onde o servidor WebSocket fica a escutar.
    12345
);

// Mantem o servidor ligado a espera de jogadores.
$server->run();
