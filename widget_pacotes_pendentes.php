<?php
// Widget reutilizável: exibe banner de aprovação de Pacote Fixo pendente no celular (Admin / Gerente)
$__cargoWidgetPacote = strtolower(trim($_COOKIE['usuario_cargo'] ?? ''));
if (in_array($__cargoWidgetPacote, ['admin', 'gerente'], true)):
?>
<div id="miPacotesPendentesZone" class="mb-3 d-none"></div>
<script>
(function() {
    const zone = document.getElementById('miPacotesPendentesZone');
    if (!zone) return;

    function escP(s) {
        return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    async function carregarPacotesPendentes() {
        try {
            const resp = await fetch('api_pacote_fixo.php', { credentials: 'same-origin', cache: 'no-store' });
            if (!resp.ok) return;
            const data = await resp.json();
            if (!data.ok || !Array.isArray(data.pendentes) || data.pendentes.length === 0) {
                zone.classList.add('d-none');
                zone.innerHTML = '';
                return;
            }

            let html = `
                <div class="card border-0 shadow-sm" style="border-radius:16px;background:linear-gradient(135deg,#fffbeb 0%,#fef3c7 100%);border:1px solid #f59e0b !important;">
                    <div class="card-body p-3">
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="badge bg-warning text-dark"><i class="bi bi-bell-fill"></i> APROVAÇÃO PENDENTE</span>
                            <strong class="text-dark">Solicitação de Pacote Fixo (${data.pendentes.length})</strong>
                        </div>
                        <div class="d-flex flex-column gap-2">
            `;

            for (const p of data.pendentes) {
                const pisoHint = p.valor_pernoite > 0
                    ? `Mín. acima de R$ ${Number(p.valor_pernoite).toFixed(2).replace('.', ',')}`
                    : 'Valor fechado';
                const limBadge = p.limite_saida
                    ? `<span class="badge bg-info-subtle text-info-emphasis border ms-1"><i class="bi bi-clock"></i> Até ${escP(p.limite_saida)}</span>`
                    : '';
                html += `
                    <div class="bg-white rounded-3 p-2 p-md-3 border d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2" data-pacote-id="${p.idlocacao}">
                        <div>
                            <div class="fw-bold text-dark">
                                Suíte ${String(p.numquarto).padStart(2, '0')} (${escP(p.tipoquarto)})
                                <span class="badge bg-light text-dark border ms-1">${escP(p.motivo)}</span>
                                ${limBadge}
                            </div>
                            <div class="small text-muted">
                                Solicitado por <strong>${escP(p.solicitado_por)}</strong> • Entrada ${escP(p.horainicio)} • ${pisoHint}
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <div class="input-group input-group-sm" style="width:140px;">
                                <span class="input-group-text fw-bold">R$</span>
                                <input type="number" step="0.50" class="form-control fw-bold inp-valor-pacote" value="${Number(p.valor_fixo).toFixed(2)}">
                            </div>
                            <button type="button" class="btn btn-sm btn-success fw-bold px-3 btn-aprovar-pacote" data-id="${p.idlocacao}">
                                <i class="bi bi-check-lg"></i> Aprovar
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-2 btn-recusar-pacote" data-id="${p.idlocacao}">
                                <i class="bi bi-x-lg"></i> Recusar
                            </button>
                        </div>
                    </div>
                `;
            }

            html += `</div></div></div>`;
            zone.innerHTML = html;
            zone.classList.remove('d-none');

            zone.querySelectorAll('.btn-aprovar-pacote').forEach(btn => {
                btn.addEventListener('click', () => responderPacote(btn.dataset.id, 'aprovar', btn));
            });
            zone.querySelectorAll('.btn-recusar-pacote').forEach(btn => {
                btn.addEventListener('click', () => responderPacote(btn.dataset.id, 'recusar', btn));
            });
        } catch (e) {}
    }

    async function responderPacote(idLoc, acao, btn) {
        const card = btn.closest('[data-pacote-id]');
        const inpVal = card ? card.querySelector('.inp-valor-pacote') : null;
        const valor = inpVal ? inpVal.value : '0';
        if (acao === 'recusar' && !confirm('Tem certeza que deseja RECUSAR esta solicitação de Pacote Fixo?')) {
            return;
        }
        btn.disabled = true;
        try {
            const body = new URLSearchParams({ acao, idlocacao: idLoc, valor });
            const resp = await fetch('api_pacote_fixo.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
                credentials: 'same-origin'
            });
            const data = await resp.json();
            if (!data.ok) {
                alert(data.erro || 'Erro ao processar solicitação.');
                btn.disabled = false;
                return;
            }
            carregarPacotesPendentes();
        } catch (e) {
            alert('Falha de comunicação com o servidor.');
            btn.disabled = false;
        }
    }

    carregarPacotesPendentes();
    setInterval(() => {
        if (!document.hidden) carregarPacotesPendentes();
    }, 15000);
})();
</script>
<?php endif; ?>
