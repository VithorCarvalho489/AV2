const API_URL = 'php/api.php';

// Alterna entre os formulários de login e cadastro, mostrando um e escondendo o outro,
// e atualiza o estado visual (classe "active") das abas correspondentes.
function switchTab(t) {
    document.getElementById('form-login').style.display = t === 'login' ? '' : 'none';
    document.getElementById('form-cad').style.display   = t === 'cad'   ? '' : 'none';
    document.getElementById('tab-login').classList.toggle('active', t === 'login');
    document.getElementById('tab-cad').classList.toggle('active',   t === 'cad');
    hideAlert('login'); hideAlert('cad');
}

// Mostra ou esconde a senha de um campo de senha, trocando o tipo do input
// entre "password" e "text" ao clicar no botão do ícone de olho.
function togglePw(id, btn) {
    const inp = document.getElementById(id);
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    btn.querySelector('circle') && (btn.querySelector('path').style.opacity = show ? '0.4' : '1');
}

// Exibe uma mensagem de alerta (erro ou sucesso) dentro do formulário informado.
function showAlert(form, msg, type) {
    const el = document.getElementById('alert-' + form);
    el.textContent = msg;
    el.className = 'alert ' + type;
    el.style.display = 'block';
}

// Esconde o alerta do formulário informado.
function hideAlert(form) {
    const el = document.getElementById('alert-' + form);
    if (el) el.style.display = 'none';
}

// Coloca um botão em estado de "carregando" (desabilitado + spinner) ou o
// devolve ao texto original, usado enquanto uma requisição está em andamento.
function setLoading(btn, loading) {
    if (loading) {
        btn.disabled = true;
        btn.dataset.label = btn.textContent;
        btn.innerHTML = '<span class="spinner"></span>Aguarde...';
    } else {
        btn.disabled = false;
        btn.textContent = btn.dataset.label || btn.textContent;
    }
}

// Envia uma requisição POST para a API com os dados informados e retorna o
// JSON de resposta já decodificado. Lança um erro amigável caso o servidor
// esteja fora do ar ou responda algo que não seja JSON válido.
async function post(data) {
    const fd = new FormData();
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    let r;
    try {
        r = await fetch(API_URL, { method: 'POST', body: fd });
    } catch (e) {
        throw new Error('Não foi possível conectar ao servidor (' + e.message + '). Verifique se o Apache está ligado no XAMPP.');
    }
    const raw = await r.text();
    try {
        return JSON.parse(raw);
    } catch (e) {
        console.error('Resposta não-JSON do servidor:', raw);
        throw new Error('O servidor respondeu algo inesperado (veja o Console do navegador, F12, para o texto completo). Início da resposta: ' + raw.slice(0, 200));
    }
}

// Exibe a tela de login/cadastro e esconde a tela principal do app.
function mostrarTelaAuth() {
    document.body.classList.add('auth-body');
    document.getElementById('tela-auth').style.display = '';
    document.getElementById('tela-app').style.display = 'none';
}

// Exibe a tela principal do app (após login) e inicializa seus dados,
// passando o nome do usuário logado para a função initApp definida em app.js.
function mostrarTelaApp(nome) {
    document.body.classList.remove('auth-body');
    document.getElementById('tela-auth').style.display = 'none';
    document.getElementById('tela-app').style.display = '';
    if (window.initApp) window.initApp(nome);
}

// Consulta o servidor para saber se já existe uma sessão de usuário ativa e,
// de acordo com o resultado, direciona para a tela do app ou para a tela de login.
// É a primeira função chamada ao carregar a página.
async function verificarSessao() {
    try {
        const r = await fetch(API_URL + '?action=verificar_sessao');
        const raw = await r.text();
        let res;
        try {
            res = JSON.parse(raw);
        } catch (e) {
            console.error('Resposta não-JSON do servidor:', raw);
            throw new Error('O servidor (php/api.php) respondeu algo que não é JSON. Isso geralmente é um erro do PHP ou do MySQL. Abra o Console (F12) para ver a resposta completa, ou acesse diretamente:\n' + API_URL + '?action=verificar_sessao');
        }
        document.getElementById('tela-carregando').style.display = 'none';
        if (res.logado) {
            mostrarTelaApp(res.nome);
        } else {
            mostrarTelaAuth();
        }
    } catch (e) {
        document.getElementById('tela-carregando').style.display = 'none';
        mostrarTelaAuth();
        showAlert('login', e.message, 'error');
    }
}

// Preenche o formulário de login com as credenciais da conta de teste (admin)
// e efetua o login automaticamente, para agilizar testes.
function loginRapidoTeste() {
    document.getElementById('login-email').value = 'admin@salao.com';
    document.getElementById('login-senha').value = 'admin123';
    doLogin();
}

// Valida os campos do formulário de login, envia as credenciais para a API e,
// se o login for bem-sucedido, mostra a mensagem de boas-vindas e abre o app.
async function doLogin() {
    hideAlert('login');
    const email = document.getElementById('login-email').value.trim();
    const senha = document.getElementById('login-senha').value;
    if (!email || !senha) { showAlert('login', 'Preencha e-mail e senha.', 'error'); return; }

    const btn = document.getElementById('btn-login');
    setLoading(btn, true);
    try {
        const res = await post({ action: 'login', email, senha });
        if (res.success) {
            document.getElementById('welcome-name').textContent = 'Olá, ' + res.nome + '!';
            document.getElementById('welcome').classList.add('show');
            setTimeout(() => { mostrarTelaApp(res.nome); }, 1400);
        } else {
            showAlert('login', res.msg, 'error');
            setLoading(btn, false);
        }
    } catch(e) {
        showAlert('login', e.message || 'Erro de comunicação. Tente novamente.', 'error');
        setLoading(btn, false);
    }
}

// Valida os campos do formulário de cadastro, envia os dados do novo usuário
// para a API e, em caso de sucesso, retorna à aba de login após uma pausa.
async function doCadastro() {
    hideAlert('cad');
    const nome  = document.getElementById('cad-nome').value.trim();
    const email = document.getElementById('cad-email').value.trim();
    const senha = document.getElementById('cad-senha').value;
    const tel   = document.getElementById('cad-tel').value.trim();

    if (!nome || !email || !senha) { showAlert('cad', 'Preencha nome, e-mail e senha.', 'error'); return; }

    const btn = document.getElementById('btn-cad');
    setLoading(btn, true);
    try {
        const res = await post({ action: 'cadastro', nome, email, senha, telefone: tel });
        if (res.success) {
            showAlert('cad', res.msg, 'success');
            setTimeout(() => switchTab('login'), 1800);
        } else {
            showAlert('cad', res.msg, 'error');
        }
        setLoading(btn, false);
    } catch(e) {
        showAlert('cad', e.message || 'Erro de comunicação. Tente novamente.', 'error');
        setLoading(btn, false);
    }
}

// Encerra a sessão do usuário no servidor e recarrega a página, voltando à tela de login.
async function doLogout() {
    try {
        await post({ action: 'logout' });
    } finally {
        location.reload();
    }
}

// Permite confirmar o formulário de login ou cadastro pressionando Enter,
// desde que a tela de autenticação esteja visível.
document.addEventListener('keydown', e => {
    const formLogin = document.getElementById('form-login');
    if (e.key !== 'Enter' || !formLogin || document.getElementById('tela-auth').style.display === 'none') return;
    if (formLogin.style.display !== 'none') doLogin();
    else doCadastro();
});

// Assim que a página termina de carregar, verifica se já existe uma sessão ativa.
document.addEventListener('DOMContentLoaded', verificarSessao);
