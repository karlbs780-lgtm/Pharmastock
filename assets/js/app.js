/**
 * PharmaStock — Utilitaires JavaScript hors-ligne (ENF-07)
 */
function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('open');
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('open');
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.modal-backdrop.open').forEach(function (m) {
            m.classList.remove('open');
        });
    }
});

document.addEventListener('click', function (e) {
    if (e.target && e.target.classList.contains('modal-backdrop')) {
        e.target.classList.remove('open');
    }
});

function formatMontantFCFA(val) {
    const n = Math.round(Number(val) || 0);
    return n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' FCFA';
}
