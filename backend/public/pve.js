import {deploymentGrid} from './play/deployment.js';
export function createBattlePanel(api, refreshVillage, mode = 'pve') {
    const isRaid = mode === 'raid';
    const isWar = mode === 'war';
    let warState;
    const element = (id) => document.getElementById(id.replace(/^pve-/, mode + '-'));
    const names = { ARM_1: 'Chiến binh', ARM_2: 'Cung thủ', ARM_4: 'Gã khổng lồ' };
    let enabled = false;
    let battle;
    let pending;
    let refreshRevision = null;
    let busy = false;
    let revision = 0;

    function message(text, error = false) {
        element('pve-status').textContent = text;
        element('pve-status').classList.toggle('error', error);
    }

    function render(next) {
        battle = next;
        const active = battle?.status === 'active';
        element('pve-start').disabled = busy || active || !enabled;
        element('pve-army').disabled = busy || active;
        element('pve-field').hidden = !battle;
        if (isWar) renderWarControls(active);
        if (isRaid || isWar) {
            const target = element('pve-target');
            target.hidden = !battle;
            target.textContent = battle ? battle.opponent.name + ' · ' + battle.opponent.trophies + ' Cúp' : '';
        }
        if (!battle) return;
        element('pve-end').disabled = busy || !active;
        element('pve-deploy').hidden = !active;
        const { score, duration_ms: duration, elapsed_ms: elapsed } = battle;
        element('pve-stars').textContent = '★'.repeat(score.stars) + '☆'.repeat(3 - score.stars);
        element('pve-stars').setAttribute('aria-label', score.stars + ' sao');
        element('pve-destruction').textContent = 'Phá hủy ' + (score.destruction_bp / 100).toLocaleString('vi-VN') + '%';
        const seconds = Math.ceil((duration - elapsed) / 1000);
        element('pve-time').textContent = active ? Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') : 'Đã kết thúc';
        const selection = element('pve-unit');
        const previous = selection.value;
        const options = battle.army.map((unit) => {
            const count = battle.remaining[unit.key] ?? 0;
            return [unit.key, (names[unit.code] ?? unit.code) + ' cấp ' + unit.level + ' ×' + count + (unit.donation_id ? ' · viện binh' : ''), count === 0];
        });
        const signature = JSON.stringify(options);
        if (selection.dataset.options !== signature) {
            selection.replaceChildren(...options.map(([key, label, depleted]) => {
                const option = new Option(label, key);
                option.disabled = depleted;
                return option;
            }));
            if ([...selection.options].some((option) => option.value === previous && !option.disabled)) {
                selection.value = previous;
            }
            selection.dataset.options = signature;
        }
        element('pve-send').disabled = busy || !active || !selection.value || !battle.remaining[selection.value];
        element('pve-x').max = battle.width - 1;
        element('pve-y').max = battle.height - 1;
        drawMap(element('pve-map'), battle);
    }

    async function requestStatus() {
        if (!enabled || busy || refreshRevision === revision) return;
        const version = revision;
        refreshRevision = version;
        try {
            const state = await api(mode);
            if (!enabled || revision !== version) return;
            if (isWar) {
                warState = state;
                renderWarControls(state.battle?.status === 'active');
            } else if (isRaid) {
                const { shield_until, guard_until, server_time } = state.protection;
                const protection = Math.max(shield_until ?? 0, guard_until ?? 0) - server_time;
                element('pve-progress').textContent = state.trophies + ' Cúp · Phí tìm trận ' + state.search_fee + ' vàng · ' +
                    (protection > 0 ? 'Bảo vệ còn ' + Math.ceil(protection / 60) + ' phút. Tìm được đối thủ sẽ bỏ bảo vệ.' : 'Làng đang mở cho đối thủ tìm trận.');
                renderRaidHistory(state.history);
                renderList(element('pve-leaderboard'), state.leaderboard.map((row) => row.name + ' · ' + row.trophies + ' Cúp'), 'Chưa có lãnh địa.');
            } else {
                element('pve-title').textContent = state.stage.display_code;
                element('pve-progress').textContent = state.progress
                    ? 'Kỷ lục ' + state.progress.best_stars + ' sao · ' + state.progress.best_destruction_bp / 100 + '%'
                    : 'Thưởng lần thắng đầu: tối đa ' + state.stage.gold_reward + ' vàng và ' + state.stage.elixir_reward + ' dầu.';
            }
            updateBattle(state.battle);
        } catch (error) {
            if (!battle && enabled && revision === version) message(error.message, true);
        } finally {
            if (refreshRevision === version) refreshRevision = null;
        }
    }

    function updateBattle(next) {
        const finished = next?.status === 'finished' && (battle?.id !== next.id || battle.status !== 'finished');
        render(next);
        if (finished) {
            const { gold, elixir, dark_elixir: dark = 0 } = next.rewards;
            if (isWar) {
                message('Đã chốt lượt đánh · ' + next.score.stars + ' sao. Thưởng được tính khi bang chiến kết thúc.');
                return;
            }
            message((next.score.stars > 0 ? 'Thắng trận' : 'Kết thúc trận') + ' · ' + next.score.stars +
                ' sao · Nhận ' + gold + ' vàng, ' + elixir + ' dầu' +
                (isRaid ? ', ' + dark + ' dầu đen · ' + formatDelta(next.trophy_delta) + ' Cúp.' : '.'));
            refreshVillage();
        }
    }

    async function send(body) {
        if (!enabled || busy) return;
        if (isWar && ['start', 'deploy_troop', 'end'].includes(body.action)) body.war_id = warState?.war?.id;
        const command = JSON.stringify(body);
        if (pending?.command !== command) pending = { command, key: crypto.randomUUID() };
        busy = true;
        revision++;
        const version = revision;
        render(battle);
        message('');
        try {
            const response = await api(mode + '/action', body, pending.key);
            if (!enabled || revision !== version) return;
            pending = undefined;
            if (isWar && response.result) {
                message(response.result.war_id ? 'Đã ghép bang chiến.' :
                    response.result.action === 'leave_queue' ? 'Đã rời hàng ghép.' : 'Đang chờ bang cùng số người.');
            } else {
                updateBattle(response.battle);
            }
            if (isRaid && body.action === 'start') refreshVillage();
            if (body.action === 'deploy_troop') message('Đã thả quân.');
        } catch (error) {
            if (!enabled || revision !== version) return;
            if (error.status && error.status < 500) pending = undefined;
            message(error.message, true);
        } finally {
            busy = false;
            if (enabled) {
                render(battle);
                if (body.action !== 'deploy_troop') requestStatus();
            }
        }
    }

    function deploy(x, y) {
        const unitKey = element('pve-unit').value;
        if (!battle || battle.status !== 'active' || !unitKey || !battle.remaining[unitKey]) return;
        if (deploymentGrid(battle)[y]?.[x] !== '0') return message('Hãy chọn ô màu xanh ngoài vùng bảo vệ.');
        send({ action: 'deploy_troop', battle_id: battle.id, unit_key: unitKey, x, y });
    }

    element('pve-start').addEventListener('click', () => {
        if (isWar) send({ action: 'start', target_base_id: Number(element('pve-opponent').value) });
        else send(isRaid ? { action: 'start' } : { action: 'start', army_mode: element('pve-army').value });
    });
    element('pve-end').addEventListener('click', () => {
        if (battle?.status === 'active') send({ action: 'end', battle_id: battle.id });
    });
    element('pve-unit').addEventListener('change', () => render(battle));
    element('pve-deploy').addEventListener('submit', (event) => {
        event.preventDefault();
        deploy(Number(element('pve-x').value), Number(element('pve-y').value));
    });
    element('pve-map').addEventListener('click', (event) => {
        if (!battle) return;
        const rect = event.target.getBoundingClientRect();
        const x = Math.floor((event.clientX - rect.left) / rect.width * battle.width);
        const y = Math.floor((event.clientY - rect.top) / rect.height * battle.height);
        element('pve-x').value = x;
        element('pve-y').value = y;
        deploy(x, y);
    });

    setInterval(() => {
        if (battle?.status === 'active' && !document.hidden) requestStatus();
    }, 400);
    if (isWar) {
        element('pve-queue').addEventListener('click', () => send({ action: 'queue', size: Number(element('pve-size').value) }));
        element('pve-leave-queue').addEventListener('click', () => send({ action: 'leave_queue' }));
        element('pve-opponent').addEventListener('change', () => renderWarControls(battle?.status === 'active'));
    }
    if (isRaid || isWar) {
        setInterval(() => {
            if (enabled && !document.hidden && battle?.status !== 'active') requestStatus();
        }, isWar ? 4000 : 15000);
    }
    if (isRaid) bindRaidReplay(api);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && enabled) requestStatus();
    });

    function renderWarControls(active) {
        const state = warState;
        const war = state?.war;
        const score = state?.board;
        const summary = element('pve-progress');
        const queue = state?.queue;
        const next = element('pve-opponent');
        let targets = [];
        if (war) {
            const scoreLine = war.clan_one_name + ' ' + score[1].stars + '★ · ' + score[2].stars + '★ ' + war.clan_two_name;
            const status = war.phase === 'preparation' ? 'Chuẩn bị · còn ' + Math.max(0, war.attack_epoch - state.server_time) + ' giây' :
                war.phase === 'attack' ? 'Đang đánh · còn ' + state.moves_left + ' lượt của bạn' :
                war.winner_clan_id === null ? 'Hòa' : (war.winner_clan_id === war.clan_one_id ? war.clan_one_name : war.clan_two_name) + ' thắng';
            const reward = state.reward;
            summary.textContent = scoreLine + ' · ' + status +
                (reward ? ' · Thưởng ' + reward.gold + ' vàng, ' + reward.elixir + ' dầu' : '') +
                (queue ? ' · Đang chờ ' + queue.roster_size + ' người mỗi phía' : '');
            if (war.phase === 'attack' && state.roster.some((member) => member.base_id === state.base_id)) {
                targets = state.roster.filter((row) => row.side !== state.side);
            }
        } else {
            summary.textContent = queue ? 'Đang chờ ghép đội ' + queue.roster_size + ' người mỗi phía.' :
                'Bang chủ hoặc phó bang có thể đưa đội vào hàng ghép.';
        }
        const signature = JSON.stringify(targets);
        if (next.dataset.options !== signature) {
            const old = next.value;
            next.replaceChildren(new Option('Chọn làng địch', ''), ...targets.map((row) => new Option(row.name, row.base_id)));
            if ([...next.options].some((option) => option.value === old)) next.value = old;
            next.dataset.options = signature;
        }
        next.disabled = active || !targets.length;
        element('pve-start').disabled = busy || active || !enabled || !next.value || !targets.length ||
            !state.moves_left || war.end_epoch - state.server_time < 120;
        element('pve-queue').disabled = busy || !enabled || !state?.can_queue || !!queue || (!!war && war.phase !== 'finished');
        element('pve-leave-queue').hidden = !queue || !state?.can_queue;
    }

    return {
        refresh: requestStatus,
        open() {
            enabled = true;
            element('pve-start').disabled = true;
            requestStatus();
        },
        close() {
            enabled = false;
            revision++;
            battle = undefined;
            warState = undefined;
            pending = undefined;
            message('');
            render(null);
        },
    };
}

function renderRaidHistory(history) {
    const list = document.getElementById('raid-history');
    const signature = JSON.stringify(history);
    if (list.dataset.history === signature) return;
    list.dataset.history = signature;
    renderList(list, history.map((item) =>
        (item.direction === 'defense' ? 'Thủ' : 'Công') + ' · ' + item.opponent_name + ' · ' +
        item.stars + ' sao tấn công · ' + formatDelta(item.trophy_delta) + ' Cúp · ' +
        item.loot_gold + ' vàng / ' + item.loot_elixir + ' dầu / ' + item.loot_dark_elixir + ' dầu đen'),
    'Chưa có trận công thủ.');
    history.forEach((item, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.battleId = item.id;
        button.textContent = 'Xem lại';
        const share = document.createElement('button');
        share.type = 'button';
        share.dataset.shareBattle = item.id;
        share.textContent = 'Chia sẻ vào bang';
        list.children[index].append(' ', button, ' ', share);
    });
}

function bindRaidReplay(api) {
    const dialog = document.getElementById('raid-replay');
    const canvas = document.getElementById('raid-replay-map');
    const status = document.getElementById('raid-replay-status');
    const position = document.getElementById('raid-replay-position');
    const play = document.getElementById('raid-replay-play');
    let replay;
    let timer;
    let request = 0;

    function pause() {
        clearTimeout(timer);
        timer = undefined;
        play.textContent = 'Phát';
    }

    function draw(index) {
        position.value = index;
        const frame = replay.frames[index];
        drawMap(canvas, { width: replay.width, height: replay.height, ...frame });
        status.textContent = (frame.elapsed_ms / 1000).toLocaleString('vi-VN') + ' giây · ' +
            frame.score.stars + ' sao · ' + frame.score.destruction_bp / 100 + '% phá hủy';
    }

    function advance() {
        const index = Number(position.value);
        const next = replay.frames[index + 1];
        if (!next) return pause();
        play.textContent = 'Tạm dừng';
        timer = setTimeout(() => {
            draw(index + 1);
            advance();
        }, next.elapsed_ms - replay.frames[index].elapsed_ms);
    }

    async function openReplay(path) {
        const current = ++request;
        canvas.hidden = position.disabled = play.disabled = true;
        status.textContent = 'Đang tải bản xem lại…';
        dialog.showModal();
        try {
            const result = await api(path);
            if (!dialog.open || request !== current) return;
            replay = result;
            position.max = replay.frames.length - 1;
            canvas.hidden = false;
            position.disabled = play.disabled = replay.frames.length < 2;
            draw(0);
            advance();
        } catch (error) {
            if (dialog.open && request === current) status.textContent = error.message;
        }
    }
    const shareKeys = new Map();
    document.getElementById('raid-history').addEventListener('click', async (event) => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.dataset.battleId) {
            return openReplay('raid/replay?battle_id=' + encodeURIComponent(button.dataset.battleId));
        }
        const battleId = Number(button.dataset.shareBattle);
        if (!battleId) return;
        const output = document.getElementById('raid-status');
        const key = shareKeys.get(battleId) ?? crypto.randomUUID();
        shareKeys.set(battleId, key);
        button.disabled = true;
        try {
            await api('clan/action', { action: 'share_replay', battle_id: battleId }, key);
            shareKeys.delete(battleId);
            output.textContent = 'Đã chia sẻ trận vào chat bang.';
        } catch (error) {
            if (error.status && error.status < 500) shareKeys.delete(battleId);
            output.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });
    document.getElementById('clan-chat').addEventListener('click', (event) => {
        const button = event.target.closest('[data-replay-message]');
        if (button) openReplay('clan/replay?message_id=' + encodeURIComponent(button.dataset.replayMessage));
    });
    position.addEventListener('input', () => {
        pause();
        draw(Number(position.value));
    });
    play.addEventListener('click', () => {
        if (timer !== undefined) return pause();
        if (position.value === position.max) draw(0);
        advance();
    });
    dialog.addEventListener('close', pause);
}

function formatDelta(delta) {
    return delta > 0 ? '+' + delta : String(delta);
}

function renderList(list, labels, empty) {
    list.replaceChildren(...(labels.length ? labels : [empty]).map((label) => {
        const item = document.createElement('li');
        item.textContent = label;
        return item;
    }));
}

export function drawMap(canvas, battle) {
    const ctx = canvas.getContext('2d');
    const tileW = canvas.width / battle.width;
    const tileH = canvas.height / battle.height;
    ctx.fillStyle = '#454438';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = '#425b40';
    const rows = battle.deployment_blocked || (battle.status ? deploymentGrid(battle) : []);
    rows.forEach((row, y) => {
        for (let x = 0; x < row.length; x++) {
            if (row[x] === '0') ctx.fillRect(x * tileW, y * tileH, tileW, tileH);
        }
    });
    ctx.strokeStyle = '#dce2bc38';
    ctx.beginPath();
    for (let x = 0; x <= battle.width; x++) {
        ctx.moveTo(x * tileW, 0);
        ctx.lineTo(x * tileW, canvas.height);
    }
    for (let y = 0; y <= battle.height; y++) {
        ctx.moveTo(0, y * tileH);
        ctx.lineTo(canvas.width, y * tileH);
    }
    ctx.stroke();
    const colors = { hall: '#c79a5c', defense: '#a35743', storage: '#a49362', mine: '#887aae', camp: '#9e855e', wall: '#908b72', building: '#9e855e' };
    const labels = { hall: 'Nhà Chính', defense: 'Tháp thủ', storage: 'Kho', camp: 'Trại quân', mine: 'Mỏ' };
    ctx.textAlign = 'center';
    ctx.font = '600 ' + Math.min(16, tileH * .68) + 'px system-ui';
    for (const object of battle.buildings) {
        const x = object.x * tileW;
        const y = object.y * tileH;
        const w = object.w * tileW;
        const h = object.h * tileH;
        ctx.fillStyle = object.hp > 0 ? colors[object.kind] : '#6d5844';
        ctx.fillRect(x + 2, y + 2, w - 4, h - 4);
        if (object.hp <= 0) continue;
        ctx.fillStyle = '#292921';
        ctx.fillRect(x + 4, y + 5, w - 8, 5);
        ctx.fillStyle = '#e9d08d';
        ctx.fillRect(x + 4, y + 5, (w - 8) * object.hp / object.max_hp, 5);
        if (labels[object.kind]) ctx.fillText(labels[object.kind], x + w / 2, y + h / 2 + 5);
    }
    for (const unit of [...battle.units, ...(battle.defenders ?? []).map((unit) => ({ ...unit, defending: true }))]) {
        const x = (unit.x + .5) * tileW;
        const y = (unit.y + .5) * tileH;
        ctx.beginPath();
        ctx.arc(x, y, Math.min(8, tileH * .34), 0, Math.PI * 2);
        ctx.fillStyle = unit.defending || unit.code === 'BOT' ? '#ef8b75' : unit.code === 'ARM_2' ? '#a7d5a3' : '#f1da92';
        ctx.fill();
        ctx.fillStyle = '#222c22';
        ctx.fillRect(x - 8, y - 13, 16, 3);
        ctx.fillStyle = '#b3e3a4';
        ctx.fillRect(x - 8, y - 13, 16 * unit.hp / unit.max_hp, 3);
    }
}
