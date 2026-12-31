<?php
$pagina_ativa = basename($_SERVER['PHP_SELF']);

function miPaginaAtiva($pagina, $pagina_ativa) {
    if (is_array($pagina)) {
        return in_array($pagina_ativa, $pagina, true) ? 'ativo' : '';
    }
    return ($pagina === $pagina_ativa) ? 'ativo' : '';
}

function miRelatorioAtivo($pagina_ativa) {
    $relatorios = [
        'FluxoCaixa.php',
        'Dre.php',
        'ExtratoDiario.php',
        'Auditoria.php',
        'Comissoes.php',
        'Estoque.php',
        'VitrineConfig.php',
        'performance.php',
        'demonstrativo_grafico.php',
        'EvolucaoVendas.php'
    ];
    return in_array($pagina_ativa, $relatorios, true) ? 'ativo' : '';
}
$mi_cargo_menu = strtolower(trim($_COOKIE['usuario_cargo'] ?? ''));
$mi_metas_ativo_comum = false;
if ($mi_cargo_menu === 'comum') {
    if (isset($mi_metas_ativo)) {
        $mi_metas_ativo_comum = (bool)$mi_metas_ativo;
    } else {
        $mi_filial_menu = strtolower(trim($_COOKIE['usuario_filial'] ?? ''));
        $mi_metas_ativo_comum = ($mi_filial_menu === 'venus');
    }
}
?>
<style>
    body {
        padding-bottom: calc(104px + env(safe-area-inset-bottom, 0px)) !important;
    }
    .mi-bottom-nav {
        position: fixed;
        left: 0;
        right: 0;
        bottom: 0;
        z-index: 1040;
        background: rgba(15, 23, 42, 0.96);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        border-top: 1px solid rgba(148, 163, 184, 0.18);
        box-shadow: 0 -8px 28px rgba(15, 23, 42, 0.22);
        padding: 6px 8px calc(6px + env(safe-area-inset-bottom, 0px)) 8px;
    }
    .mi-bottom-nav-inner {
        max-width: 620px;
        margin: 0 auto;
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 8px;
        align-items: center;
    }
    .mi-bottom-nav-inner.mi-nav-comum {
        max-width: 420px;
        grid-template-columns: repeat(2, 1fr);
    }
    .mi-nav-link {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 3px;
        padding: 7px 6px;
        border-radius: 12px;
        color: #94a3b8 !important;
        text-decoration: none !important;
        font-size: 0.74rem;
        font-weight: 600;
        letter-spacing: 0.1px;
        transition: all 0.16s ease;
        border: none;
        background: transparent;
        width: 100%;
        cursor: pointer;
    }
    .mi-nav-link:hover {
        color: #f8fafc !important;
        background: rgba(255, 255, 255, 0.07);
    }
    .mi-nav-link.ativo,
    .mi-nav-link[aria-expanded="true"] {
        color: #ffffff !important;
        background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
        box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
    }
    .mi-nav-link svg {
        width: 20px;
        height: 20px;
        flex-shrink: 0;
    }
    .mi-dropup-menu {
        min-width: 280px !important;
        border: 1px solid #e2e8f0 !important;
        border-radius: 16px !important;
        padding: 10px !important;
        margin-bottom: 12px !important;
        box-shadow: 0 18px 40px -10px rgba(15, 23, 42, 0.28) !important;
        background: #ffffff !important;
    }
    .mi-menu-section {
        font-size: 0.67rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.7px;
        color: #94a3b8;
        padding: 6px 10px 4px 10px;
    }
    .mi-drop-item {
        display: flex !important;
        align-items: center;
        gap: 11px;
        padding: 8px 10px !important;
        border-radius: 10px !important;
        color: #0f172a !important;
        text-decoration: none !important;
        transition: background 0.14s ease;
    }
    .mi-drop-item:hover {
        background: #f1f5f9 !important;
    }
    .mi-drop-item.ativo {
        background: #eff6ff !important;
        color: #1d4ed8 !important;
    }
    .mi-drop-icon {
        width: 34px;
        height: 34px;
        border-radius: 9px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .mi-drop-icon svg {
        width: 17px;
        height: 17px;
    }
    .mi-drop-title {
        font-size: 0.86rem;
        font-weight: 700;
        line-height: 1.15;
    }
    .mi-drop-desc {
        font-size: 0.72rem;
        color: #64748b;
        line-height: 1.2;
    }
    .mi-menu-divider {
        height: 1px;
        background: #e2e8f0;
        margin: 6px 8px;
    }
    @media print {
        body { padding-bottom: 0 !important; }
        .mi-bottom-nav, .bottom-navbar { display: none !important; }
    }
</style>

<?php if ($mi_cargo_menu !== 'comum' || $mi_metas_ativo_comum): ?>
<nav class="mi-bottom-nav bottom-navbar" aria-label="Navegação principal">
    <?php if ($mi_cargo_menu === 'comum'): ?>
    <div class="mi-bottom-nav-inner mi-nav-comum">
        <!-- 1. Quartos -->
        <a href="quartos.php" class="mi-nav-link <?= miPaginaAtiva('quartos.php', $pagina_ativa); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                <rect x="14" y="14" width="7" height="7" rx="1"></rect>
                <rect x="3" y="14" width="7" height="7" rx="1"></rect>
            </svg>
            <span>Quartos</span>
        </a>

        <!-- 2. Minhas Metas -->
        <a href="Comissoes.php" class="mi-nav-link <?= miPaginaAtiva('Comissoes.php', $pagina_ativa); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"></path>
                <path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"></path>
                <path d="M4 22h16"></path>
                <path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"></path>
                <path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"></path>
                <path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"></path>
            </svg>
            <span>Minhas Metas</span>
        </a>
    </div>
    <?php else: ?>
    <div class="mi-bottom-nav-inner">
        <!-- 1. Home -->
        <a href="principal.php" class="mi-nav-link <?= miPaginaAtiva(['principal.php', 'AtualCaixa.php'], $pagina_ativa); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 10.5L12 3l9 7.5"></path>
                <path d="M5 9.5V20a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9.5"></path>
                <path d="M9 21V13h6v8"></path>
            </svg>
            <span>Home</span>
        </a>

        <!-- 2. Consultas (Produtos + Locações unificados em abas) -->
        <a href="Consultas.php" class="mi-nav-link <?= miPaginaAtiva(['Consultas.php', 'RelatorioProdutos.php', 'RelatorioLocacoes.php'], $pagina_ativa); ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="7"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                <line x1="8" y1="11" x2="14" y2="11"></line>
                <line x1="11" y1="8" x2="11" y2="14"></line>
            </svg>
            <span>Consultas</span>
        </a>

        <!-- 4. Relatórios & Financeiro (Dropup organizado em 2 blocos) -->
        <div class="dropup w-100">
            <button type="button"
                    class="mi-nav-link <?= miRelatorioAtivo($pagina_ativa); ?>"
                    id="dropdownRelatorios"
                    data-bs-toggle="dropdown"
                    aria-expanded="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="18" y1="20" x2="18" y2="10"></line>
                    <line x1="12" y1="20" x2="12" y2="4"></line>
                    <line x1="6" y1="20" x2="6" y2="14"></line>
                </svg>
                <span>Relatórios</span>
            </button>

            <div class="dropdown-menu dropdown-menu-end mi-dropup-menu" aria-labelledby="dropdownRelatorios">
                <div class="mi-menu-section">Financeiro</div>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('FluxoCaixa.php', $pagina_ativa); ?>" href="FluxoCaixa.php">
                    <span class="mi-drop-icon" style="background:#dcfce7;color:#15803d;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 1v22"></path><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Fluxo de Caixa</div>
                        <div class="mi-drop-desc">Receitas, despesas e taxas</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('Dre.php', $pagina_ativa); ?>" href="Dre.php">
                    <span class="mi-drop-icon" style="background:#dbeafe;color:#1d4ed8;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">DRE Gerencial</div>
                        <div class="mi-drop-desc">Faturamento, médias e pagamentos</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('ExtratoDiario.php', $pagina_ativa); ?>" href="ExtratoDiario.php">
                    <span class="mi-drop-icon" style="background:#f1f5f9;color:#334155;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Extrato Diário</div>
                        <div class="mi-drop-desc">Fechamentos por turno de caixa</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('Auditoria.php', $pagina_ativa); ?>" href="Auditoria.php">
                    <span class="mi-drop-icon" style="background:#fee2e2;color:#b91c1c;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><path d="M9 12l2 2 4-4"></path></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Auditoria &amp; Raio-X</div>
                        <div class="mi-drop-desc">Eventos críticos e ranking por operador</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('Comissoes.php', $pagina_ativa); ?>" href="Comissoes.php">
                    <span class="mi-drop-icon" style="background:#fef3c7;color:#d97706;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"></path><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"></path><path d="M4 22h16"></path><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"></path><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"></path><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"></path></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Metas &amp; Bônus</div>
                        <div class="mi-drop-desc">Comissões por suíte, pratos e simulador</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('Estoque.php', $pagina_ativa); ?>" href="Estoque.php">
                    <span class="mi-drop-icon" style="background:#dcfce7;color:#047857;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline><line x1="12" y1="22.08" x2="12" y2="12"></line></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Estoque &amp; Compras</div>
                        <div class="mi-drop-desc">Lista de compras, margem e movimentações</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('VitrineConfig.php', $pagina_ativa); ?>" href="VitrineConfig.php">
                    <span class="mi-drop-icon" style="background:#ffe4e6;color:#e11d48;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Vitrine &amp; Reservas Online</div>
                        <div class="mi-drop-desc">Site próprio do motel com disponibilidade ao vivo</div>
                    </span>
                </a>

                <div class="mi-menu-divider"></div>
                <div class="mi-menu-section">Análises &amp; Gráficos</div>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('performance.php', $pagina_ativa); ?>" href="performance.php">
                    <span class="mi-drop-icon" style="background:#ede9fe;color:#6d28d9;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Lucratividade &amp; IA</div>
                        <div class="mi-drop-desc">RevPAR, ocupação e previsão</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('demonstrativo_grafico.php', $pagina_ativa); ?>" href="demonstrativo_grafico.php">
                    <span class="mi-drop-icon" style="background:#fef3c7;color:#b45309;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path><path d="M22 12A10 10 0 0 0 12 2v10z"></path></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Demonstrativo Gráfico</div>
                        <div class="mi-drop-desc">Caixas, produtos e suítes</div>
                    </span>
                </a>

                <a class="dropdown-item mi-drop-item <?= miPaginaAtiva('EvolucaoVendas.php', $pagina_ativa); ?>" href="EvolucaoVendas.php">
                    <span class="mi-drop-icon" style="background:#cffafe;color:#0e7490;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline><polyline points="17 6 23 6 23 12"></polyline></svg>
                    </span>
                    <span>
                        <div class="mi-drop-title">Evolução Anual</div>
                        <div class="mi-drop-desc">Comparativo mês a mês no ano</div>
                    </span>
                </a>
            </div>
        </div>
    </div>
    <?php endif; ?>
</nav>
<?php endif; ?>
