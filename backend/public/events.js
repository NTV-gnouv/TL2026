const timezone = 'Asia/Ho_Chi_Minh';

function displayTime(epoch) {
    return new Intl.DateTimeFormat('vi-VN', {
        timeZone: timezone, dateStyle: 'short', timeStyle: 'short',
    }).format(epoch * 1000);
}

function localInput(epoch) {
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
    }).formatToParts(epoch * 1000);
    const fields = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    return fields.year + '-' + fields.month + '-' + fields.day + 'T' + fields.hour + ':' + fields.minute + ':' + fields.second;
}

export function createEventsPanel({ api, sendCommand, refresh, rewardLine }) {
    const element = (id) => document.getElementById(id);
    let state;
    let saving = false;
    let draftId;
    let pending;
    let generation = 0;

    function adminMessage(message, error = false) {
        element('event-admin-status').textContent = message;
        element('event-admin-status').classList.toggle('error', error);
    }

    function renderList(id, rows, empty, draw) {
        const list = element(id);
        const signature = JSON.stringify(rows);
        if (list.dataset.signature === signature) return;
        list.dataset.signature = signature;
        if (!rows.length) {
            const row = document.createElement('li');
            row.textContent = empty;
            list.replaceChildren(row);
        } else {
            list.replaceChildren(...rows.map(draw));
        }
    }

    function text(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    }

    function button(label, listener, disabled = false) {
        const node = text('button', label);
        node.type = 'button';
        node.disabled = disabled;
        node.addEventListener('click', listener);
        return node;
    }

    function drawTask(task, schedule = '') {
        const card = document.createElement('li');
        const { expired, claimed_at: claimed, completed_at: complete, missing_room: missing } = task;
        const status = claimed ? 'Đã nhận' : expired ? 'Đã hết hạn' : !complete ?
            'Tiến độ ' + task.current_count + '/' + task.target_count :
            Object.keys(missing).length ? 'Cần thêm chỗ: ' + rewardLine(missing) : 'Hoàn thành';
        card.append(text('strong', task.title), text('small', schedule), text('p', 'Thưởng ' + rewardLine(task.reward)), text('small', status));
        if (!claimed) card.append(button('Nhận thưởng', () => sendCommand({ action: 'claim_timed', objective_id: task.id }), task.disabled));
        return card;
    }

    function render(snapshot, changing = false) {
        state = snapshot;
        if (!snapshot) {
            element('event-admin').hidden = true;
            return;
        }
        const daily = snapshot.tasks.filter((task) => task.period === 'daily').map((task) => ({ ...task, disabled: changing || !task.claimable }));
        element('daily-reset').textContent = 'Ngày ' + snapshot.daily.cycle + ' · đổi lúc 00:00 giờ Việt Nam.';
        renderList('daily-tasks', daily, 'Chưa có nhiệm vụ ngày.', (task) => drawTask(task));
        const scheduled = snapshot.events.filter((event) => event.status === 'scheduled')
            .map((event) => ({
                ...event,
                task: snapshot.tasks.find((task) => task.event_run_id === event.id),
                changing,
            }))
            .sort((a, b) => (a.phase === 'open' ? 0 : a.phase === 'upcoming' ? 1 : 2) -
                (b.phase === 'open' ? 0 : b.phase === 'upcoming' ? 1 : 2) || a.starts_at - b.starts_at);
        renderList('event-tasks', scheduled, 'Chưa có sự kiện được lên lịch.', (event) => {
            const schedule = 'Mở ' + displayTime(event.starts_at) + ' · đóng ' + displayTime(event.ends_at) + ' (giờ Việt Nam)';
            if (event.task) return drawTask({ ...event.task, disabled: changing || !event.task.claimable }, schedule);
            const card = document.createElement('li');
            card.append(text('strong', event.rules.title), text('small', schedule),
                text('p', 'Thưởng ' + rewardLine(event.rules.reward)),
                text('small', event.phase === 'closed' ? 'Đã đóng' : 'Sắp mở'));
            return card;
        });
        element('event-admin').hidden = !snapshot.can_manage;
        if (!snapshot.can_manage) return;
        const select = element('event-template');
        const templates = Object.entries(snapshot.templates);
        if (select.options.length !== templates.length) {
            select.replaceChildren(...templates.map(([code, value]) => new Option(value.label, code)));
        }
        element('event-save').disabled = saving;
        const rows = snapshot.events.map((event) => ({ ...event, saving }));
        renderList('event-runs', rows, 'Chưa có bản nháp.', (event) => {
            const card = document.createElement('li');
            const phases = { draft: 'Nháp', upcoming: 'Đã lên lịch', open: 'Đang mở', closed: 'Đã đóng', cancelled: 'Đã hủy' };
            card.append(text('strong', event.rules.title), text('small',
                phases[event.phase] + ' · ' + displayTime(event.starts_at) + ' – ' + displayTime(event.ends_at)));
            if (event.phase === 'draft') {
                card.append(button('Sửa nháp', () => editDraft(event), saving),
                    button('Lên lịch', () => manage({ action: 'schedule', event_id: event.id }), saving));
            }
            if (['draft', 'upcoming', 'open'].includes(event.phase)) {
                card.append(button('Hủy', () => manage({ action: 'cancel', event_id: event.id }), saving));
            }
            return card;
        });
    }

    function editDraft(event) {
        draftId = event?.id;
        element('event-draft').reset();
        element('event-save').textContent = draftId ? 'Cập nhật bản nháp' : 'Lưu bản nháp';
        if (!event) return;
        element('event-title').value = event.rules.title;
        element('event-template').value = event.rules.template;
        element('event-target').value = event.rules.target;
        element('event-start').value = localInput(event.starts_at);
        element('event-end').value = localInput(event.ends_at);
    }

    async function manage(payload) {
        if (saving) return;
        const command = JSON.stringify(payload);
        if (pending?.command !== command) pending = { command, key: crypto.randomUUID() };
        const version = generation;
        saving = true;
        render(state);
        try {
            const { result } = await api('events/manage', payload, pending.key);
            if (version !== generation) return;
            pending = undefined;
            if (result.action === 'save_draft') draftId = result.event_id;
            else if (draftId === result.event_id) editDraft();
            element('event-save').textContent = draftId ? 'Cập nhật bản nháp' : 'Lưu bản nháp';
            adminMessage({ save_draft: 'Đã lưu bản nháp.', schedule: 'Đã lên lịch sự kiện.', cancel: 'Đã hủy sự kiện.' }[result.action]);
            await refresh();
        } catch (error) {
            if (version !== generation) return;
            if (error.status && error.status < 500) pending = undefined;
            adminMessage(error.message, true);
        } finally {
            saving = false;
            if (version === generation) render(state);
        }
    }

    element('event-new').addEventListener('click', () => editDraft());
    element('event-draft').addEventListener('submit', (event) => {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        manage({
            action: 'save_draft', ...(draftId ? { event_id: draftId } : {}),
            title: fields.get('title'), template: fields.get('template'), target: Number(fields.get('target')),
            starts_at: Date.parse(fields.get('starts_at') + '+07:00') / 1000,
            ends_at: Date.parse(fields.get('ends_at') + '+07:00') / 1000,
        });
    });

    return {
        render,
        close() {
            generation++;
            pending = undefined;
            editDraft();
            adminMessage('');
            render(null);
        },
    };
}
