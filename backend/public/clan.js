export function createClanPanel(api, refreshWar) {
    const el = (id) => document.getElementById('clan-' + id);
    const names = { ARM_1: 'Chiến binh', ARM_2: 'Cung thủ', ARM_4: 'Gã khổng lồ' };
    const purpose = { attack: 'công', defense: 'thủ' };
    let enabled = false;
    let busy = false;
    let revision = 0;
    let refreshRevision = null;
    let pending;

    function status(message, error = false) {
        el('status').textContent = message;
        el('status').classList.toggle('error', error);
    }

    function choices(select, items, empty) {
        const signature = JSON.stringify(items);
        if (select.dataset.options === signature) return;
        const previous = select.value;
        select.replaceChildren(new Option(empty, ''), ...items.map(([value, label]) => new Option(label, value)));
        if ([...select.options].some((option) => option.value === previous)) select.value = previous;
        select.dataset.options = signature;
    }

    function button(label, callback) {
        const action = document.createElement('button');
        action.type = 'button';
        action.textContent = label;
        action.addEventListener('click', callback);
        return action;
    }

    function listItem(label, ...buttons) {
        const item = document.createElement('li');
        item.append(document.createTextNode(label), ...buttons);
        return item;
    }

    function render(state) {
        el('entrance').hidden = !!state.clan;
        el('member').hidden = !state.clan;
        if (!state.clan) {
            choices(el('directory'), state.directory.filter((clan) => clan.join_policy !== 'closed').map((clan) => [
                clan.id, clan.name + ' · ' + clan.member_count + ' thành viên' + (clan.join_policy === 'approval' ? ' · duyệt đơn' : ''),
            ]), 'Chọn bang');
            return;
        }
        el('info').textContent = state.clan.name + ' · ' + state.members.length + '/50 thành viên' +
            (state.clan.description ? ' · ' + state.clan.description : '');
        const chat = el('chat');
        const signature = JSON.stringify(state.chat);
        if (chat.dataset.messages !== signature) {
            chat.replaceChildren(...state.chat.map((entry) => {
                if (entry.battle_id === null) return listItem(entry.sender + ': ' + entry.message);
                const replay = button('Xem lại');
                replay.dataset.replayMessage = entry.id;
                return listItem(entry.sender + ' đã chia sẻ một trận đánh. ', replay);
            }));
            chat.dataset.messages = signature;
        }
        const labels = { leader: 'Bang chủ', officer: 'Phó bang', member: 'Thành viên' };
        el('roster').replaceChildren(...state.members.map((member) => listItem(member.name + ' · ' + labels[member.role] + ' · ' + member.trophies + ' Cúp')));
        el('leave').hidden = state.clan.role === 'leader';
        el('applications').hidden = state.clan.role === 'member' || !state.applications.length;
        el('applicants').replaceChildren(...state.applications.map((entry) => listItem(entry.name,
            button('Duyệt', () => send({ action: 'approve', base_id: entry.base_id })),
            button('Từ chối', () => send({ action: 'decline', base_id: entry.base_id })))));
        const inventory = state.reinforcements.map((row) => (names[row.code] ?? row.code) + ' cấp ' + row.level + ' ×' + row.quantity + ' (' + purpose[row.purpose] + ')');
        el('aid').textContent = 'Nhà Bang ' + state.used_space + '/' + state.capacity + ' chỗ' + (inventory.length ? ' · ' + inventory.join(', ') : '');
        const own = state.requests.filter((request) => request.recipient_base_id === state.base_id);
        for (const kind of ['attack', 'defense']) {
            el('request-' + kind).disabled = state.used_space >= state.capacity || own.some((request) => request.purpose === kind);
        }
        el('own-requests').replaceChildren(...own.map((request) => listItem('Đang xin quân ' + purpose[request.purpose],
            button('Hủy yêu cầu', () => send({ action: 'cancel_request', request_id: request.id })))));
        choices(el('request-list'), state.requests.filter((request) => request.recipient_base_id !== state.base_id)
            .map((request) => [request.id, request.name + ' · quân ' + purpose[request.purpose]]), 'Chọn yêu cầu');
        choices(el('donate-unit'), state.donatable.map((unit) => [
            unit.code + ':' + unit.level, (names[unit.code] ?? unit.code) + ' cấp ' + unit.level + ' ×' + unit.quantity,
        ]), 'Chọn quân');
    }

    async function load() {
        if (!enabled || busy || refreshRevision === revision) return;
        const version = revision;
        refreshRevision = version;
        try {
            const state = await api('clan');
            if (enabled && revision === version) render(state);
        } catch (error) {
            if (enabled && revision === version) status(error.message, true);
        } finally {
            if (refreshRevision === version) refreshRevision = null;
        }
    }

    async function send(body) {
        if (!enabled || busy) return;
        const command = JSON.stringify(body);
        if (pending?.command !== command) pending = { command, key: crypto.randomUUID() };
        busy = true;
        const version = ++revision;
        try {
            const { result } = await api('clan/action', body, pending.key);
            if (!enabled || revision !== version) return;
            pending = undefined;
            const messages = {
                create: 'Đã tạo bang.', join: result.pending ? 'Đã gửi đơn gia nhập.' : 'Đã gia nhập bang.',
                approve: 'Đã duyệt thành viên.', decline: 'Đã từ chối đơn.', leave: 'Đã rời bang.',
                request: 'Đã mở yêu cầu quân viện.', cancel_request: 'Đã hủy yêu cầu.', donate: 'Đã gửi viện binh.',
                chat: 'Đã gửi tin nhắn.',
            };
            status(messages[body.action]);
            if (body.action === 'chat') {
                if (el('chat-message').value.trim() === body.message) el('chat-message').value = '';
            } else {
                refreshWar();
            }
        } catch (error) {
            if (!enabled || revision !== version) return;
            if (error.status && error.status < 500) pending = undefined;
            status(error.message, true);
        } finally {
            busy = false;
            if (enabled) load();
        }
    }

    el('create').addEventListener('submit', (event) => {
        event.preventDefault();
        send({ action: 'create', ...Object.fromEntries(new FormData(event.currentTarget)) });
    });
    el('join').addEventListener('submit', (event) => {
        event.preventDefault();
        send({ action: 'join', clan_id: Number(el('directory').value) });
    });
    el('leave').addEventListener('click', () => send({ action: 'leave' }));
    el('chat-form').addEventListener('submit', (event) => {
        event.preventDefault();
        const message = el('chat-message').value.trim();
        if (message) send({ action: 'chat', message });
    });
    for (const kind of ['attack', 'defense']) {
        el('request-' + kind).addEventListener('click', () => send({ action: 'request', purpose: kind }));
    }
    el('donate').addEventListener('submit', (event) => {
        event.preventDefault();
        const [code, level] = el('donate-unit').value.split(':');
        send({
            action: 'donate', request_id: Number(el('request-list').value),
            code, level: Number(level), quantity: Number(el('donate-qty').value),
        });
    });
    setInterval(() => { if (!document.hidden) load(); }, 8000);

    return {
        open() {
            enabled = true;
            load();
        },
        close() {
            enabled = false;
            revision++;
            pending = undefined;
            el('entrance').hidden = false;
            el('member').hidden = true;
            el('chat-message').value = '';
            status('');
        },
    };
}
