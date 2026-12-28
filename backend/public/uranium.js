export function createUraniumPanel(api, refreshVillage) {
    const el = (name) => document.getElementById('uranium-' + name);
    const names = ['Giảm thời gian phục hồi Vua, Hậu, Thần', 'Tăng máu quân lính', 'Tăng sát thương quân lính',
        'Tăng máu công trình', 'Tăng sát thương công trình', 'Tăng tốc độ di chuyển lính'];
    let model;
    let generation = 0;
    let busy = false;
    let pending;

    function quote() {
        if (!model) return;
        const quantity = Number(el('quantity').value);
        const shop = model.shop;
        const credit = model.clan ? Math.floor(quantity * shop.contributedRate / 100) : 0;
        el('quote').textContent = quantity > 0 ? Math.floor(quantity * shop.price) + ' G' +
            (credit ? ' · cống hiến ' + credit.toLocaleString('vi-VN') + ' Uranium cho bang' : '') : '';
    }

    function render(state) {
        model = state;
        el('balances').textContent = 'Cá nhân ' + state.personal_balance +
            (state.temple ? '/' + state.temple.capacity : ' · cần Đền Thờ') +
            (state.clan ? ' · Bang ' + state.clan.balance + ' Uranium' : '');
        el('week').textContent = state.purchase_week ?
            'Đã mua tuần này ' + state.weekly_totals.personal + '/' + state.shop.maxBuy :
            'Cửa hàng chưa có lịch tuần đã xác minh.';
        const quantity = el('quantity');
        quantity.min = quantity.step = state.shop.unit;
        quantity.max = state.shop.maxBuy;
        if (!quantity.value) quantity.value = state.shop.unit;
        el('submit').disabled = busy || !state.purchase_week || !state.temple;
        quote();
        el('skills').replaceChildren(...state.skills.map((skill) => {
            const row = document.createElement('li');
            row.textContent = names[skill.id - 1] + ' · Cấp ' + skill.level;
            if (skill.next) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Nâng · ' + skill.next.uranium + ' Uranium cá nhân';
                button.disabled = busy || state.hall_level < 7 || state.clan_level < skill.level + 1
                    || state.personal_balance < skill.next.uranium;
                button.addEventListener('click', () => send({
                    action: 'upgrade_skill', skill_id: skill.id, expected_level: skill.level,
                }));
                row.append(' ', button);
            }
            return row;
        }));
    }

    async function load() {
        if (!el('panel').open || busy) return;
        const version = ++generation;
        try {
            const state = await api('uranium/shop');
            if (version === generation) render(state);
        } catch (error) {
            if (version === generation) el('status').textContent = error.message;
        }
    }

    async function send(body) {
        if (busy || !model) return;
        const signature = JSON.stringify(body);
        if (pending?.signature !== signature) pending = { signature, key: crypto.randomUUID() };
        const version = ++generation;
        busy = true;
        render(model);
        try {
            await api('uranium/action', body, pending.key);
            if (version !== generation) return;
            pending = undefined;
            el('status').textContent = body.action === 'buy' ? 'Đã mua Uranium.' : 'Đã lưu cấp kỹ năng.';
            refreshVillage();
        } catch (error) {
            if (version !== generation) return;
            if (error.status < 500) pending = undefined;
            el('status').textContent = error.message;
        } finally {
            busy = false;
            if (version === generation) {
                render(model);
                load();
            }
        }
    }

    el('panel').addEventListener('toggle', load);
    el('quantity').addEventListener('input', quote);
    el('buy').addEventListener('submit', (event) => {
        event.preventDefault();
        send({ action: 'buy', quantity: Number(el('quantity').value) });
    });
    return {
        refresh: load,
        close() {
            generation++;
            el('panel').open = false;
            el('status').textContent = '';
            model = pending = undefined;
        },
    };
}
