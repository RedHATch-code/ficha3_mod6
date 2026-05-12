<?php

// Define o namespace para o autoload do Composer encontrar esta classe.
namespace MyApp;

// Interface obrigatoria do Ratchet para criar um componente WebSocket.
use Ratchet\MessageComponentInterface;
// Representa cada cliente ligado ao servidor.
use Ratchet\ConnectionInterface;

// Classe principal do servidor WebSocket do jogo.
class Socket implements MessageComponentInterface {
    // Guarda todas as ligacoes abertas no servidor.
    private \SplObjectStorage $clients;
    // Guarda qual ligacao e o jogador X e qual ligacao e o jogador O.
    private array $players = [
        // Ainda nao existe jogador X ligado.
        'X' => null,
        // Ainda nao existe jogador O ligado.
        'O' => null,
    ];
    // Guarda o estado das 9 casas do tabuleiro.
    private array $board = ["", "", "", "", "", "", "", "", ""];
    // Guarda de quem e a vez atual.
    private string $turn = 'X';
    // Guarda o vencedor; fica null enquanto nao houver vencedor.
    private ?string $winner = null;
    // Guarda se o jogo acabou empatado.
    private bool $draw = false;

    // Funcao chamada quando o objeto Socket e criado.
    public function __construct()
    {
        // Cria uma estrutura para guardar varios clientes WebSocket.
        $this->clients = new \SplObjectStorage;
    }

    // Funcao chamada automaticamente quando um cliente abre ligacao.
    public function onOpen(ConnectionInterface $conn) {
        // Guarda a nova ligacao na lista de clientes.
        $this->clients->attach($conn);

        // Atribui X, O ou spectator ao cliente que acabou de entrar.
        $symbol = $this->assignSymbol($conn);
        // Mostra no terminal quem entrou e com que simbolo.
        echo "New connection! ({$conn->resourceId}) as {$symbol}\n";

        // Envia para este cliente o simbolo que lhe foi atribuido.
        $this->send($conn, [
            // Tipo da mensagem: atribuicao inicial.
            'type' => 'assign',
            // Simbolo recebido: X, O ou spectator.
            'symbol' => $symbol,
            // ID interno da ligacao.
            'id' => $conn->resourceId,
        ]);
        // Envia o estado atualizado do jogo a todos os clientes.
        $this->broadcastState();
    }

    // Funcao chamada automaticamente quando chega uma mensagem de um cliente.
    public function onMessage(ConnectionInterface $from, $msg) {
        // Converte a mensagem JSON recebida para array PHP.
        $data = json_decode($msg, true);

        // Confirma se a mensagem tem formato valido e tem campo "type".
        if (!is_array($data) || !isset($data['type'])) {
            // Envia erro ao cliente que mandou uma mensagem invalida.
            $this->sendError($from, 'Mensagem invalida.');
            // Para a funcao para nao continuar a tratar dados invalidos.
            return;
        }

        // Se a mensagem for uma jogada.
        if ($data['type'] === 'move') {
            // Trata a jogada recebida.
            $this->handleMove($from, $data);
            // Para aqui porque a mensagem ja foi tratada.
            return;
        }

        // Se a mensagem for um pedido para reiniciar.
        if ($data['type'] === 'restart') {
            // Reinicia o jogo.
            $this->handleRestart($from);
            // Para aqui porque a mensagem ja foi tratada.
            return;
        }

        // Se o tipo da mensagem nao for conhecido, envia erro.
        $this->sendError($from, 'Tipo de mensagem desconhecido.');
    }

    // Funcao chamada automaticamente quando um cliente fecha a ligacao.
    public function onClose(ConnectionInterface $conn) {
        // Descobre se quem saiu era X, O ou spectator.
        $symbol = $this->getSymbol($conn);

        // Se saiu um jogador real, liberta esse lugar.
        if ($symbol === 'X' || $symbol === 'O') {
            // Remove o jogador da lista.
            $this->players[$symbol] = null;
            // Reinicia o tabuleiro porque falta um jogador.
            $this->resetGame();
        }

        // Remove a ligacao da lista geral de clientes.
        $this->clients->detach($conn);
        // Escreve no terminal que a ligacao fechou.
        echo "Connection {$conn->resourceId} has disconnected\n";
        // Atualiza todos os clientes que ficaram ligados.
        $this->broadcastState();
    }

    // Funcao chamada automaticamente quando acontece um erro no WebSocket.
    public function onError(ConnectionInterface $conn, \Exception $e) {
        // Escreve o erro no terminal.
        echo "Error: {$e->getMessage()}\n";
        // Fecha a ligacao com problema.
        $conn->close();
    }

    // Funcao que decide se o novo cliente fica como X, O ou spectator.
    private function assignSymbol(ConnectionInterface $conn): string
    {
        // Percorre os lugares dos jogadores.
        foreach ($this->players as $symbol => $player) {
            // Se houver um lugar livre.
            if ($player === null) {
                // Guarda esta ligacao nesse lugar.
                $this->players[$symbol] = $conn;
                // Devolve o simbolo atribuido.
                return $symbol;
            }
        }

        // Se X e O ja estiverem ocupados, o cliente fica espectador.
        return 'spectator';
    }

    // Funcao que descobre o simbolo de uma ligacao.
    private function getSymbol(ConnectionInterface $conn): string
    {
        // Percorre os jogadores X e O.
        foreach ($this->players as $symbol => $player) {
            // Compara o ID da ligacao guardada com o ID da ligacao recebida.
            if ($player !== null && $player->resourceId === $conn->resourceId) {
                // Se encontrou, devolve X ou O.
                return $symbol;
            }
        }

        // Se nao for X nem O, e espectador.
        return 'spectator';
    }

    // Funcao que trata uma jogada enviada pelo cliente.
    private function handleMove(ConnectionInterface $from, array $data): void
    {
        // Descobre se quem jogou e X, O ou spectator.
        $symbol = $this->getSymbol($from);
        // Le a posicao enviada; se nao existir, usa -1 para indicar erro.
        $index = isset($data['index']) ? (int) $data['index'] : -1;

        // Bloqueia jogadas de espectadores.
        if ($symbol !== 'X' && $symbol !== 'O') {
            // Envia erro a quem tentou jogar.
            $this->sendError($from, 'Es espectador e nao podes jogar.');
            // Para a funcao.
            return;
        }

        // Bloqueia jogadas depois de o jogo terminar.
        if ($this->winner !== null || $this->draw) {
            // Envia erro porque ja ha resultado.
            $this->sendError($from, 'O jogo ja terminou.');
            // Para a funcao.
            return;
        }

        // Verifica se o jogador esta a jogar na sua vez.
        if ($symbol !== $this->turn) {
            // Envia erro se nao for a vez dele.
            $this->sendError($from, 'Ainda nao e a tua vez.');
            // Para a funcao.
            return;
        }

        // Verifica se a posicao existe e se a casa esta vazia.
        if ($index < 0 || $index > 8 || $this->board[$index] !== '') {
            // Envia erro se a jogada for invalida.
            $this->sendError($from, 'Jogada invalida.');
            // Para a funcao.
            return;
        }

        // Escreve X ou O na posicao escolhida.
        $this->board[$index] = $symbol;
        // Verifica se esta jogada criou um vencedor.
        $this->winner = $this->findWinner();
        // Verifica se deu empate: sem vencedor e sem casas vazias.
        $this->draw = $this->winner === null && !in_array('', $this->board, true);

        // Se ainda nao acabou, muda a vez para o outro jogador.
        if ($this->winner === null && !$this->draw) {
            // Alterna entre X e O.
            $this->turn = $this->turn === 'X' ? 'O' : 'X';
        }

        // Envia o novo estado do jogo a todos os clientes.
        $this->broadcastState();
    }

    // Funcao que trata o pedido de reiniciar o jogo.
    private function handleRestart(ConnectionInterface $from): void
    {
        // Descobre quem pediu o restart.
        $symbol = $this->getSymbol($from);

        // So jogadores X e O podem reiniciar.
        if ($symbol !== 'X' && $symbol !== 'O') {
            // Envia erro se for espectador.
            $this->sendError($from, 'So os jogadores podem reiniciar.');
            // Para a funcao.
            return;
        }

        // Limpa o estado do jogo.
        $this->resetGame();
        // Envia o novo estado limpo a todos.
        $this->broadcastState();
    }

    // Funcao que coloca o jogo no estado inicial.
    private function resetGame(): void
    {
        // Limpa as 9 casas.
        $this->board = ["", "", "", "", "", "", "", "", ""];
        // Define que X joga primeiro.
        $this->turn = 'X';
        // Remove vencedor antigo.
        $this->winner = null;
        // Remove empate antigo.
        $this->draw = false;
    }

    // Funcao que verifica se existe vencedor.
    private function findWinner(): ?string
    {
        // Lista todas as combinacoes que ganham.
        $patterns = [
            // Linha de cima.
            [0, 1, 2],
            // Coluna da esquerda.
            [0, 3, 6],
            // Coluna da direita.
            [2, 5, 8],
            // Linha de baixo.
            [6, 7, 8],
            // Linha do meio.
            [3, 4, 5],
            // Coluna do meio.
            [1, 4, 7],
            // Diagonal principal.
            [0, 4, 8],
            // Diagonal secundaria.
            [2, 4, 6],
        ];

        // Percorre cada combinacao vencedora.
        foreach ($patterns as $pattern) {
            // Guarda as tres posicoes da combinacao.
            [$a, $b, $c] = $pattern;

            // Verifica se as tres casas estao preenchidas com o mesmo simbolo.
            if ($this->board[$a] !== '' && $this->board[$a] === $this->board[$b] && $this->board[$b] === $this->board[$c]) {
                // Devolve X ou O como vencedor.
                return $this->board[$a];
            }
        }

        // Se nenhuma combinacao ganhou, nao ha vencedor.
        return null;
    }

    // Funcao que envia o estado completo do jogo a todos os clientes.
    private function broadcastState(): void
    {
        // Percorre todos os clientes ligados.
        foreach ($this->clients as $client) {
            // Envia a cada cliente o estado atual.
            $this->send($client, [
                // Tipo da mensagem: estado do jogo.
                'type' => 'state',
                // Tabuleiro completo.
                'board' => $this->board,
                // Jogador que tem a vez.
                'turn' => $this->turn,
                // Vencedor, se existir.
                'winner' => $this->winner,
                // Se o jogo empatou.
                'draw' => $this->draw,
                // Simbolo deste cliente especifico.
                'symbol' => $this->getSymbol($client),
                // Informa se os lugares X e O estao ocupados.
                'players' => [
                    // true se existe jogador X.
                    'X' => $this->players['X'] !== null,
                    // true se existe jogador O.
                    'O' => $this->players['O'] !== null,
                ],
            ]);
        }
    }

    // Funcao que envia uma mensagem de erro para um cliente.
    private function sendError(ConnectionInterface $conn, string $message): void
    {
        // Usa a funcao send para enviar um JSON de erro.
        $this->send($conn, [
            // Tipo da mensagem: erro.
            'type' => 'error',
            // Texto do erro.
            'message' => $message,
        ]);
    }

    // Funcao generica para enviar dados por WebSocket.
    private function send(ConnectionInterface $conn, array $payload): void
    {
        // Converte o array PHP para JSON e envia pela ligacao WebSocket.
        $conn->send(json_encode($payload));
    }
}
