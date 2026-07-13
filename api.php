<?php

// Transforma qualquer erro inesperado em uma resposta JSON legível, em vez de
// deixar o PHP gerar uma página de erro em HTML que quebraria o front-end.
set_exception_handler(function ($e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'msg' => 'Erro no servidor: ' . $e->getMessage()]);
    exit;
});

// A partir do PHP 8.1 o mysqli passou a lançar exceção por padrão em vez de
// apenas preencher $conn->connect_error, o que geraria uma página de erro em
// HTML e quebraria o front-end quando o MySQL estiver desligado. Este ajuste
// mantém o comportamento clássico, previsível, usado no restante do arquivo.
if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}

// Credenciais de acesso ao banco de dados MySQL usado pela aplicação.
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'salao_beleza');

// Abre (ou reaproveita) a conexão com o MySQL. Na primeira chamada, também
// garante que o banco e as tabelas existam através de setupDatabase().
function getDB(): mysqli {
    static $conn = null;
    if ($conn === null) {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS);
        if ($conn->connect_error) {
            header('Content-Type: application/json');
            die(json_encode(['success' => false, 'msg' => 'Não foi possível conectar ao MySQL: ' . $conn->connect_error . '. Verifique se o serviço MySQL está ligado no painel do XAMPP.']));
        }
        setupDatabase($conn);
    }
    return $conn;
}

// Garante que a tabela "agendamentos" tenha as colunas de pagamento
// (forma_pagamento, codigo_pagamento, valor_pago), adicionando-as caso o
// banco tenha sido criado por uma versão anterior da aplicação.
function migrarColunasPagamento(mysqli $conn): void {
    $res = $conn->query("SHOW COLUMNS FROM agendamentos LIKE 'forma_pagamento'");
    if ($res && $res->num_rows === 0) {
        $conn->query("ALTER TABLE agendamentos
            ADD COLUMN forma_pagamento ENUM('cartao','pix') DEFAULT NULL,
            ADD COLUMN codigo_pagamento VARCHAR(40) DEFAULT NULL,
            ADD COLUMN valor_pago DECIMAL(8,2) DEFAULT NULL");
    }
}

// Cria o banco de dados e todas as tabelas da aplicação caso ainda não
// existam, e popula o banco com dados iniciais (usuário admin, tipos de
// cabelo, profissionais, serviços e horários de disponibilidade) na primeira
// execução, quando a tabela de usuários está vazia.
function setupDatabase(mysqli $conn): void {
    $conn->query("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db(DB_NAME);

    // Tabela de contas de usuário (clientes e administradores).
    $conn->query("
        CREATE TABLE IF NOT EXISTS usuarios (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            nome        VARCHAR(120)        NOT NULL,
            email       VARCHAR(180)        NOT NULL UNIQUE,
            senha_hash  VARCHAR(255)        NOT NULL,
            telefone    VARCHAR(20),
            tipo        ENUM('cliente','admin') DEFAULT 'cliente',
            criado_em   TIMESTAMP           DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
    ");

    // Tabela dos profissionais (cabeleireiros) do salão.
    $conn->query("
        CREATE TABLE IF NOT EXISTS cabeleireiros (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            nome        VARCHAR(120)        NOT NULL,
            especialidade VARCHAR(200),
            foto_url    VARCHAR(300),
            ativo       TINYINT(1)          DEFAULT 1,
            criado_em   TIMESTAMP           DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
    ");

    // Tabela dos tipos de cabelo usados para filtrar os serviços.
    $conn->query("
        CREATE TABLE IF NOT EXISTS tipos_cabelo (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            nome        VARCHAR(80)         NOT NULL,
            descricao   TEXT
        ) ENGINE=InnoDB
    ");

    // Tabela dos serviços oferecidos pelo salão (preço, duração, tipo de cabelo associado).
    $conn->query("
        CREATE TABLE IF NOT EXISTS servicos (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            nome            VARCHAR(120)    NOT NULL,
            descricao       TEXT,
            preco           DECIMAL(8,2)    NOT NULL,
            duracao_min     INT             NOT NULL,
            tipo_cabelo_id  INT,
            ativo           TINYINT(1)      DEFAULT 1,
            FOREIGN KEY (tipo_cabelo_id) REFERENCES tipos_cabelo(id) ON DELETE SET NULL
        ) ENGINE=InnoDB
    ");

    // Tabela de relação entre usuários e seus profissionais favoritos.
    $conn->query("
        CREATE TABLE IF NOT EXISTS favoritos (
            usuario_id      INT NOT NULL,
            cabeleireiro_id INT NOT NULL,
            PRIMARY KEY (usuario_id, cabeleireiro_id),
            FOREIGN KEY (usuario_id)      REFERENCES usuarios(id)      ON DELETE CASCADE,
            FOREIGN KEY (cabeleireiro_id) REFERENCES cabeleireiros(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ");

    // Tabela dos agendamentos feitos pelos clientes, incluindo os dados do
    // pagamento simulado (forma, código e valor pago).
    $conn->query("
        CREATE TABLE IF NOT EXISTS agendamentos (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            usuario_id      INT             NOT NULL,
            cabeleireiro_id INT             NOT NULL,
            servico_id      INT             NOT NULL,
            data_hora       DATETIME        NOT NULL,
            status          ENUM('pendente','confirmado','cancelado','concluido') DEFAULT 'pendente',
            observacoes     TEXT,
            forma_pagamento ENUM('cartao','pix') DEFAULT NULL,
            codigo_pagamento VARCHAR(40)    DEFAULT NULL,
            valor_pago      DECIMAL(8,2)    DEFAULT NULL,
            criado_em       TIMESTAMP       DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (usuario_id)      REFERENCES usuarios(id)      ON DELETE CASCADE,
            FOREIGN KEY (cabeleireiro_id) REFERENCES cabeleireiros(id) ON DELETE CASCADE,
            FOREIGN KEY (servico_id)      REFERENCES servicos(id)      ON DELETE CASCADE
        ) ENGINE=InnoDB
    ");

    migrarColunasPagamento($conn);

    // Tabela com os horários de expediente de cada profissional por dia da semana.
    $conn->query("
        CREATE TABLE IF NOT EXISTS disponibilidade (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            cabeleireiro_id INT NOT NULL,
            dia_semana      TINYINT NOT NULL,
            hora_inicio     TIME NOT NULL,
            hora_fim        TIME NOT NULL,
            FOREIGN KEY (cabeleireiro_id) REFERENCES cabeleireiros(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
    ");

    // Dados iniciais (seed): só são inseridos uma única vez, quando a tabela
    // de usuários ainda está vazia (primeira execução da aplicação).
    $row = $conn->query("SELECT COUNT(*) as n FROM usuarios")->fetch_assoc();
    if ((int)$row['n'] === 0) {
        $hash = password_hash('admin123', PASSWORD_BCRYPT);
        $conn->query("INSERT INTO usuarios (nome, email, senha_hash, tipo) VALUES ('Administrador', 'admin@salao.com', '$hash', 'admin')");

        $conn->query("INSERT INTO tipos_cabelo (nome, descricao) VALUES
            ('Liso',    'Cabelo naturalmente liso ou quimicamente alisado'),
            ('Ondulado','Apresenta ondas suaves e volume médio'),
            ('Cacheado','Cachos definidos com bastante volume'),
            ('Crespo',  'Fios muito enrolados e com alto volume')
        ");

        $conn->query("INSERT INTO cabeleireiros (nome, especialidade) VALUES
            ('Amanda Lins',   'Cortes femininos e coloração'),
            ('Carlos Duarte', 'Cortes masculinos e barba'),
            ('Fernanda Melo', 'Tratamentos capilares e escova'),
            ('Rodrigo Silva', 'Coloração e mechas')
        ");

        $conn->query("INSERT INTO servicos (nome, descricao, preco, duracao_min, tipo_cabelo_id) VALUES
            ('Corte Feminino',    'Corte clássico ou moderno',             80.00,  60, NULL),
            ('Corte Masculino',   'Corte social ou degradê',               50.00,  40, NULL),
            ('Escova Progressiva','Alisamento de longa duração',          250.00, 180, 3),
            ('Coloração Completa','Tintura em toda a extensão do cabelo', 180.00, 120, NULL),
            ('Mechas e Luzes',    'Técnicas de iluminação dos fios',      200.00, 150, NULL),
            ('Hidratação',        'Máscara de reconstrução capilar',       90.00,  60, NULL),
            ('Manicure',          'Unhas das mãos',                        45.00,  50, NULL),
            ('Pedicure',          'Unhas dos pés',                         55.00,  60, NULL)
        ");

        // Define o expediente padrão de todos os profissionais: das 8h às 18h
        // de segunda a sexta (dias 1 a 5) e das 8h às 14h aos sábados (dia 6).
        for ($cab = 1; $cab <= 4; $cab++) {
            for ($dia = 1; $dia <= 5; $dia++) {
                $conn->query("INSERT INTO disponibilidade (cabeleireiro_id, dia_semana, hora_inicio, hora_fim)
                    VALUES ($cab, $dia, '08:00', '18:00')");
            }
            $conn->query("INSERT INTO disponibilidade (cabeleireiro_id, dia_semana, hora_inicio, hora_fim)
                VALUES ($cab, 6, '08:00', '14:00')");
        }
    }
}

// Verifica se a string informada é uma data válida no formato Y-m-d,
// usada para validar o campo de data recebido do front-end.
function diaSemanaValido(string $data): bool {
    $d = DateTime::createFromFormat('Y-m-d', $data);
    return $d && $d->format('Y-m-d') === $data;
}

session_start();
header('Content-Type: application/json');

// Informa ao front-end se já existe uma sessão de usuário ativa, e o nome
// desse usuário, para decidir entre mostrar a tela de login ou a do app.
if (isset($_GET['action']) && $_GET['action'] === 'verificar_sessao') {
    if (isset($_SESSION['user_id'])) {
        echo json_encode(['success' => true, 'logado' => true, 'nome' => $_SESSION['user_nome']]);
    } else {
        echo json_encode(['success' => true, 'logado' => false]);
    }
    exit;
}

// Encerra a sessão do usuário atual (logout).
if (isset($_POST['action']) && $_POST['action'] === 'logout') {
    session_unset();
    session_destroy();
    echo json_encode(['success' => true]);
    exit;
}

// Ações que não exigem sessão ativa (login e cadastro) e ações que exigem
// o usuário estar autenticado (todo o restante da API).
$authActions = ['login', 'cadastro'];
$apiActions  = [
    'listar_tipos_cabelo', 'listar_servicos', 'listar_cabeleireiros', 'toggle_favorito',
    'listar_horarios', 'criar_agendamento', 'listar_meus_agendamentos', 'cancelar_agendamento'
];

if (isset($_POST['action']) && in_array($_POST['action'], $authActions, true)) {
    $db = getDB();

    // Autentica o usuário pelo e-mail e senha e, se válidos, abre a sessão.
    if ($_POST['action'] === 'login') {
        $email = trim($_POST['email'] ?? '');
        $senha = $_POST['senha'] ?? '';

        if (!$email || !$senha) {
            echo json_encode(['success' => false, 'msg' => 'Preencha todos os campos.']);
            exit;
        }

        $stmt = $db->prepare("SELECT id, nome, senha_hash, tipo FROM usuarios WHERE email = ?");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        if ($user && password_verify($senha, $user['senha_hash'])) {
            $_SESSION['user_id']   = $user['id'];
            $_SESSION['user_nome'] = $user['nome'];
            $_SESSION['user_tipo'] = $user['tipo'];
            echo json_encode(['success' => true, 'nome' => $user['nome'], 'tipo' => $user['tipo']]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'E-mail ou senha inválidos.']);
        }
        exit;
    }

    // Cria uma nova conta de cliente, validando os campos e garantindo que o
    // e-mail ainda não esteja cadastrado antes de gravar a senha com hash.
    if ($_POST['action'] === 'cadastro') {
        $nome     = trim($_POST['nome']     ?? '');
        $email    = trim($_POST['email']    ?? '');
        $senha    = $_POST['senha']         ?? '';
        $telefone = trim($_POST['telefone'] ?? '');

        if (!$nome || !$email || !$senha) {
            echo json_encode(['success' => false, 'msg' => 'Preencha nome, e-mail e senha.']);
            exit;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'msg' => 'E-mail inválido.']);
            exit;
        }
        if (strlen($senha) < 6) {
            echo json_encode(['success' => false, 'msg' => 'A senha deve ter ao menos 6 caracteres.']);
            exit;
        }

        $check = $db->prepare("SELECT id FROM usuarios WHERE email = ?");
        $check->bind_param('s', $email);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'msg' => 'Este e-mail já está cadastrado.']);
            exit;
        }

        $hash = password_hash($senha, PASSWORD_BCRYPT);
        $ins  = $db->prepare("INSERT INTO usuarios (nome, email, senha_hash, telefone) VALUES (?, ?, ?, ?)");
        $ins->bind_param('ssss', $nome, $email, $hash, $telefone);
        $ins->execute();

        echo json_encode(['success' => true, 'msg' => 'Cadastro realizado! Faça login.']);
        exit;
    }
}

// A partir daqui, todas as ações exigem uma sessão de usuário ativa.
$acaoRecebida = $_POST['action'] ?? $_GET['action'] ?? '';
if ($acaoRecebida !== '' && in_array($acaoRecebida, $apiActions, true)) {

    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['success' => false, 'msg' => 'Sessão expirada. Faça login novamente.']);
        exit;
    }

    $usuarioId = (int)$_SESSION['user_id'];
    $db = getDB();

    switch ($acaoRecebida) {

        // Lista todos os tipos de cabelo cadastrados, usados como filtro de serviços.
        case 'listar_tipos_cabelo': {
            $res = $db->query("SELECT id, nome, descricao FROM tipos_cabelo ORDER BY nome");
            echo json_encode(['success' => true, 'dados' => $res->fetch_all(MYSQLI_ASSOC)]);
            break;
        }

        // Lista os serviços ativos, opcionalmente filtrados por tipo de cabelo
        // (sempre incluindo os serviços genéricos, sem tipo de cabelo associado).
        case 'listar_servicos': {
            $tipoCabeloId = isset($_GET['tipo_cabelo_id']) ? (int)$_GET['tipo_cabelo_id'] : 0;
            if ($tipoCabeloId > 0) {
                $stmt = $db->prepare("SELECT id, nome, descricao, preco, duracao_min, tipo_cabelo_id FROM servicos WHERE ativo = 1 AND (tipo_cabelo_id = ? OR tipo_cabelo_id IS NULL) ORDER BY nome");
                $stmt->bind_param('i', $tipoCabeloId);
                $stmt->execute();
                $res = $stmt->get_result();
            } else {
                $res = $db->query("SELECT id, nome, descricao, preco, duracao_min, tipo_cabelo_id FROM servicos WHERE ativo = 1 ORDER BY nome");
            }
            echo json_encode(['success' => true, 'dados' => $res->fetch_all(MYSQLI_ASSOC)]);
            break;
        }

        // Lista os profissionais ativos, indicando quais são favoritos do
        // usuário logado e priorizando-os no topo da lista.
        case 'listar_cabeleireiros': {
            $stmt = $db->prepare("
                SELECT c.id, c.nome, c.especialidade, c.foto_url,
                       EXISTS(SELECT 1 FROM favoritos f WHERE f.usuario_id = ? AND f.cabeleireiro_id = c.id) AS favorito
                FROM cabeleireiros c
                WHERE c.ativo = 1
                ORDER BY favorito DESC, c.nome
            ");
            $stmt->bind_param('i', $usuarioId);
            $stmt->execute();
            $res = $stmt->get_result();
            echo json_encode(['success' => true, 'dados' => $res->fetch_all(MYSQLI_ASSOC)]);
            break;
        }

        // Adiciona ou remove um profissional dos favoritos do usuário logado,
        // alternando o estado atual (toggle).
        case 'toggle_favorito': {
            $cabeleireiroId = (int)($_POST['cabeleireiro_id'] ?? 0);
            if (!$cabeleireiroId) {
                echo json_encode(['success' => false, 'msg' => 'Profissional inválido.']);
                break;
            }
            $stmt = $db->prepare("SELECT 1 FROM favoritos WHERE usuario_id = ? AND cabeleireiro_id = ?");
            $stmt->bind_param('ii', $usuarioId, $cabeleireiroId);
            $stmt->execute();
            $existe = $stmt->get_result()->num_rows > 0;

            if ($existe) {
                $del = $db->prepare("DELETE FROM favoritos WHERE usuario_id = ? AND cabeleireiro_id = ?");
                $del->bind_param('ii', $usuarioId, $cabeleireiroId);
                $del->execute();
                echo json_encode(['success' => true, 'favorito' => false]);
            } else {
                $ins = $db->prepare("INSERT INTO favoritos (usuario_id, cabeleireiro_id) VALUES (?, ?)");
                $ins->bind_param('ii', $usuarioId, $cabeleireiroId);
                $ins->execute();
                echo json_encode(['success' => true, 'favorito' => true]);
            }
            break;
        }

        // Calcula os horários livres de um profissional em uma data, combinando
        // o expediente cadastrado (disponibilidade) com a duração do serviço
        // escolhido, os horários já ocupados e, se for hoje, o horário atual.
        case 'listar_horarios': {
            $cabeleireiroId = (int)($_GET['cabeleireiro_id'] ?? 0);
            $servicoId      = (int)($_GET['servico_id'] ?? 0);
            $data           = $_GET['data'] ?? '';

            if (!$cabeleireiroId || !$servicoId || !diaSemanaValido($data)) {
                echo json_encode(['success' => false, 'msg' => 'Dados inválidos para consulta de horários.']);
                break;
            }

            $hoje = new DateTime('today');
            $dataObj = DateTime::createFromFormat('Y-m-d', $data);
            if ($dataObj < $hoje) {
                echo json_encode(['success' => true, 'dados' => []]);
                break;
            }

            // Duração do serviço escolhido, usada para calcular o tamanho de cada horário disponível.
            $stmtServico = $db->prepare("SELECT duracao_min FROM servicos WHERE id = ?");
            $stmtServico->bind_param('i', $servicoId);
            $stmtServico->execute();
            $servico = $stmtServico->get_result()->fetch_assoc();
            if (!$servico) {
                echo json_encode(['success' => false, 'msg' => 'Serviço não encontrado.']);
                break;
            }
            $duracao = (int)$servico['duracao_min'];

            // Blocos de expediente do profissional para o dia da semana da data escolhida.
            $diaSemana = (int)$dataObj->format('w');
            $stmtDisp = $db->prepare("SELECT hora_inicio, hora_fim FROM disponibilidade WHERE cabeleireiro_id = ? AND dia_semana = ?");
            $stmtDisp->bind_param('ii', $cabeleireiroId, $diaSemana);
            $stmtDisp->execute();
            $blocos = $stmtDisp->get_result()->fetch_all(MYSQLI_ASSOC);

            // Horários já ocupados por outros agendamentos (não cancelados) nesse dia.
            $stmtOcup = $db->prepare("SELECT TIME(data_hora) AS hora FROM agendamentos WHERE cabeleireiro_id = ? AND DATE(data_hora) = ? AND status != 'cancelado'");
            $stmtOcup->bind_param('is', $cabeleireiroId, $data);
            $stmtOcup->execute();
            $ocupados = array_column($stmtOcup->get_result()->fetch_all(MYSQLI_ASSOC), 'hora');

            $agora = new DateTime();
            $ehHoje = $dataObj->format('Y-m-d') === $hoje->format('Y-m-d');

            // Percorre cada bloco de expediente gerando os horários possíveis a
            // cada intervalo igual à duração do serviço, descartando os que já
            // estão ocupados e, se a data é hoje, os que já passaram.
            $horarios = [];
            foreach ($blocos as $bloco) {
                $atual = DateTime::createFromFormat('H:i:s', $bloco['hora_inicio']);
                $fim   = DateTime::createFromFormat('H:i:s', $bloco['hora_fim']);
                while (true) {
                    $proximo = clone $atual;
                    $proximo->modify("+{$duracao} minutes");
                    if ($proximo > $fim) break;

                    $horaStr = $atual->format('H:i:s');
                    $disponivel = !in_array($horaStr, $ocupados);

                    if ($ehHoje) {
                        $candidato = DateTime::createFromFormat('Y-m-d H:i:s', $data . ' ' . $horaStr);
                        if ($candidato < $agora) $disponivel = false;
                    }

                    if ($disponivel) {
                        $horarios[] = $atual->format('H:i');
                    }
                    $atual = $proximo;
                }
            }

            sort($horarios);
            echo json_encode(['success' => true, 'dados' => $horarios]);
            break;
        }

        // Confirma um agendamento: valida os dados e a forma de pagamento,
        // verifica se o horário ainda está livre, simula o pagamento gerando
        // um código de confirmação fictício e grava o agendamento no banco.
        case 'criar_agendamento': {
            $cabeleireiroId = (int)($_POST['cabeleireiro_id'] ?? 0);
            $servicoId      = (int)($_POST['servico_id'] ?? 0);
            $data           = $_POST['data'] ?? '';
            $hora           = $_POST['hora'] ?? '';
            $observacoes    = trim($_POST['observacoes'] ?? '');
            $formaPagamento = $_POST['forma_pagamento'] ?? '';

            if (!$cabeleireiroId || !$servicoId || !diaSemanaValido($data) || !preg_match('/^\d{2}:\d{2}$/', $hora)) {
                echo json_encode(['success' => false, 'msg' => 'Preencha todos os dados do agendamento.']);
                break;
            }

            if (!in_array($formaPagamento, ['cartao', 'pix'], true)) {
                echo json_encode(['success' => false, 'msg' => 'Selecione uma forma de pagamento válida.']);
                break;
            }

            $stmtServico = $db->prepare("SELECT preco FROM servicos WHERE id = ? AND ativo = 1");
            $stmtServico->bind_param('i', $servicoId);
            $stmtServico->execute();
            $servico = $stmtServico->get_result()->fetch_assoc();
            if (!$servico) {
                echo json_encode(['success' => false, 'msg' => 'Serviço não encontrado.']);
                break;
            }
            $valorPago = (float)$servico['preco'];

            $dataHora = $data . ' ' . $hora . ':00';

            // Confere se, entre o momento em que os horários foram listados e
            // agora, esse horário não foi ocupado por outro agendamento.
            $stmtCheck = $db->prepare("SELECT id FROM agendamentos WHERE cabeleireiro_id = ? AND data_hora = ? AND status != 'cancelado'");
            $stmtCheck->bind_param('is', $cabeleireiroId, $dataHora);
            $stmtCheck->execute();
            if ($stmtCheck->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'msg' => 'Este horário já foi reservado. Escolha outro.']);
                break;
            }

            // Pagamento simulado: nenhuma cobrança real acontece, apenas geramos
            // um código de confirmação fictício para fins de demonstração.
            $codigoPagamento = 'PAG-' . strtoupper(bin2hex(random_bytes(4)));

            $ins = $db->prepare("INSERT INTO agendamentos (usuario_id, cabeleireiro_id, servico_id, data_hora, observacoes, forma_pagamento, codigo_pagamento, valor_pago, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'confirmado')");
            $ins->bind_param('iiissssd', $usuarioId, $cabeleireiroId, $servicoId, $dataHora, $observacoes, $formaPagamento, $codigoPagamento, $valorPago);

            if ($ins->execute()) {
                echo json_encode([
                    'success'         => true,
                    'msg'             => 'Pagamento confirmado e agendamento realizado com sucesso!',
                    'codigo_pagamento'=> $codigoPagamento,
                    'valor_pago'      => $valorPago,
                    'forma_pagamento' => $formaPagamento
                ]);
            } else {
                echo json_encode(['success' => false, 'msg' => 'Não foi possível concluir o agendamento.']);
            }
            break;
        }

        // Lista todos os agendamentos do usuário logado, do mais recente para
        // o mais antigo, já com os dados do serviço e do profissional.
        case 'listar_meus_agendamentos': {
            $stmt = $db->prepare("
                SELECT a.id, a.data_hora, a.status, a.observacoes,
                       a.forma_pagamento, a.codigo_pagamento, a.valor_pago,
                       s.nome AS servico_nome, s.preco, s.duracao_min,
                       c.nome AS cabeleireiro_nome
                FROM agendamentos a
                JOIN servicos s      ON s.id = a.servico_id
                JOIN cabeleireiros c ON c.id = a.cabeleireiro_id
                WHERE a.usuario_id = ?
                ORDER BY a.data_hora DESC
            ");
            $stmt->bind_param('i', $usuarioId);
            $stmt->execute();
            echo json_encode(['success' => true, 'dados' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
            break;
        }

        // Cancela um agendamento do usuário logado, desde que ele ainda não
        // tenha sido concluído.
        case 'cancelar_agendamento': {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("UPDATE agendamentos SET status = 'cancelado' WHERE id = ? AND usuario_id = ? AND status != 'concluido'");
            $stmt->bind_param('ii', $id, $usuarioId);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                echo json_encode(['success' => true, 'msg' => 'Agendamento cancelado.']);
            } else {
                echo json_encode(['success' => false, 'msg' => 'Não foi possível cancelar este agendamento.']);
            }
            break;
        }
    }
    exit;
}
