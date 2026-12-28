import { createBattlePanel, drawMap } from './pve.js';
import { createClanPanel } from './clan.js';
import { createEventsPanel } from './events.js';
import { createUraniumPanel } from './uranium.js';

const element = (id) => document.getElementById(id);
const form = element('auth-form');
const submit = element('submit');
const status = element('status');
const names = {
    AMC_1: 'Trại quân', BDH_1: 'Nhà thợ xây', CLC_1: 'Nhà Bang',
    RES_1: 'Mỏ vàng', RES_2: 'Mỏ dầu', RES_3: 'Mỏ dầu đen', TOW_1: 'Nhà Chính',
    STO_1: 'Kho vàng', STO_2: 'Kho dầu', STO_3: 'Kho dầu đen', DEF_1: 'Pháo',
    DEF_2: 'Tháp cung', BAR_1: 'Nhà lính', BAR_2: 'Nhà lính dầu đen', WAL_1: 'Tường',
    KQB_1: 'Hoàng đế', KQB_2: 'Nữ hoàng', KQB_3: 'Đền thờ', KQB_4: 'Đại Pháp Sư', KQB_5: 'Đại Pháp Sư',
};
let mode = 'login';
let villageState;
let catalog = [];
let changing = false;
let refreshVersion = 0;
let pendingCommand;
let finishQuote;
let tutorialWave;
let tutorialBusy = false;
let tutorialGeneration = 0;
const toolActions = ['starter_items', 'use_item', 'clear', 'claim_obstacle', 'buy_builder', 'quote_finish', 'quick_finish'];
const armyNames = {
    ARM_1: 'Chiến binh', ARM_2: 'Cung thủ', ARM_3: 'Đạo tặc', ARM_4: 'Gã khổng lồ',
    ARM_5: 'Cảm tử quân', ARM_6: 'Bom bay', ARM_7: 'Pháp sư', ARM_8: 'Thiên sứ', ARM_9: 'Rồng',
    SPE_1: 'Sấm sét', SPE_2: 'Hồi máu', SPE_3: 'Tăng sức mạnh', SPE_4: 'Mở lối', SPE_5: 'Đóng băng',
};
const productionNames = { train: 'Huấn luyện', brew: 'Chế phép', research: 'Nghiên cứu' };
const resources = { gold: 'Vàng', elixir: 'Dầu', dark_elixir: 'Dầu đen', premium_g: 'G', trophies: 'Cúp' };

function statusMessage(message, error = false) {
    status.textContent = message;
    status.classList.toggle('error', error);
}

async function api(path, body, operationKey) {
    const options = body === undefined ? {} : {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            ...(operationKey ? { 'Idempotency-Key': operationKey } : {}),
        },
        body: JSON.stringify(body),
    };
    const response = await fetch('/api/' + path, options);
    const value = await response.json();
    if (!response.ok) {
        const error = new Error(value.error);
        error.status = response.status;
        throw error;
    }
    return value;
}

function selectMode(next) {
    mode = next;
    element('login-tab').setAttribute('aria-pressed', String(mode === 'login'));
    element('register-tab').setAttribute('aria-pressed', String(mode === 'register'));
    element('password').autocomplete = mode === 'register' ? 'new-password' : 'current-password';
    element('register-hint').hidden = mode !== 'register';
    submit.textContent = mode === 'register' ? 'Tạo tài khoản và làng' : 'Đăng nhập';
    statusMessage('');
}

function displayVillage(account, village) {
    element('handle').textContent = account.handle;
    element('identity').hidden = false;
    element('entrance').hidden = true;
    element('village').hidden = false;
    renderVillage(village);
    statusMessage('');
}

function renderVillage(village) {
    villageState = village;
    element('village-name').textContent = village.name;
    element('resources').replaceChildren(...Object.entries(resources).map(([key, label]) => {
        const item = document.createElement('div');
        const term = document.createElement('dt');
        const data = document.createElement('dd');
        term.textContent = label;
        data.textContent = village.capacity[key] === undefined ? village[key] : village[key] + '/' + village.capacity[key];
        item.append(term, data);
        return item;
    }));
    const buildings = village.objects.filter((object) => object.category === 'building');
    const obstacles = village.objects.length - buildings.length;
    element('village-summary').textContent = [
        village.map_width + '×' + village.map_height + ' ô',
        village.builders.length + ' thợ xây',
        obstacles + ' chướng ngại',
    ].join(' · ');
    renderChoices(element('object-choice'), buildings.map((object) => [
        object.id, (names[object.code] ?? object.code) + ' · cấp ' + object.level +
            ' · (' + object.tile_x + ', ' + object.tile_y + ')',
    ]), 'Chọn công trình');
    renderChoices(element('build-choice'), village.buildable_codes.map((code) => {
        const config = catalog.find((row) => row.code === code && row.level === 1);
        return [code, (names[code] ?? code) + (config ? ' · ' + describeCost(config) : '')];
    }), 'Chọn loại công trình');
    renderActions();
    renderProduction();
    renderOnboarding();
    renderBuilderTools();
    events.render(village.timed_objectives, changing);
    renderTutorial();
}

async function openVillage(account) {
    const [{ village }, { entries }] = await Promise.all([api('village'), api('catalog/map')]);
    catalog = entries;
    displayVillage(account, village);
    pve.open();
    raid.open();
    war.open();
    clan.open();
    if (village.tutorial?.started_ms) loadTutorial();
}

function renderTutorial() {
    const tutorial = villageState?.tutorial;
    element('starter-tutorial').hidden = !tutorial;
    if (!tutorial) return;
    const stage = tutorial.stage;
    const remaining = villageState.builders.find((builder) => builder.object_id === tutorial.cannon_id)?.finishes_at;
    const messages = {
        place_cannon: 'Bước 1/4 · Đặt một khẩu Pháo để bảo vệ làng.',
        build_cannon: 'Bước 2/4 · Chờ thợ xây hoàn thành Pháo' +
            (remaining ? ' · còn ' + Math.max(0, remaining - villageState.server_time) + ' giây.' : '.'),
        defense_ready: 'Bước 3/4 · Pháo đã sẵn sàng. Bắt đầu đợt thủ làng để xem Pháo tự đánh bot.',
        defending: 'Bước 3/4 · Đang thủ làng. Trận hướng dẫn dùng bản chụp làng.',
        counterattack: 'Bước 4/4 · Dùng quân tập trận để phản công. Đạt ít nhất một sao và kết thúc trận để nhận ' +
            tutorial.reward_g + ' G.',
        complete: 'Đã hoàn thành hướng dẫn và nhận ' + tutorial.reward_g + ' G.',
    };
    const villageStep = stage === 'complete' ? tutorial.post_stage : null;
    const buildingCode = { build_gold_storage: 'STO_1', build_elixir_storage: 'STO_2', upgrade_hall: 'TOW_1' }[villageStep];
    const pendingBuilding = villageState.objects.find((object) => object.code === buildingCode && object.job_action);
    const job = pendingBuilding && villageState.builders.find((builder) => builder.object_id === pendingBuilding.id);
    const barrack = villageState.objects.find((object) => object.code === 'BAR_1' && object.job_action !== 'build');
    const pendingBarrack = villageState.objects.find((object) => object.code === 'BAR_1' && object.job_action === 'build');
    const training = villageState.production.jobs.some((entry) => entry.action === 'train');
    const goal = {
        buy_builder: ['Bước 1/5 · Đặt Nhà Thợ Xây thứ hai để mở thêm một thợ.', 'Chọn vị trí Nhà Thợ Xây'],
        build_gold_storage: ['Bước 2/5 · Xây Kho Vàng và chờ thợ hoàn thành.', 'Chọn vị trí Kho Vàng'],
        build_elixir_storage: ['Bước 3/5 · Xây Kho Dầu và chờ thợ hoàn thành.', 'Chọn vị trí Kho Dầu'],
        train_troops: [barrack ? 'Bước 4/5 · Huấn luyện ít nhất một quân và chờ quân vào kho.' :
            'Bước 4/5 · Xây Nhà lính trước để huấn luyện quân.', barrack ? 'Mở huấn luyện' : 'Chọn vị trí Nhà lính'],
        upgrade_hall: ['Bước 5/5 · Nâng Nhà Chính lên cấp 2.' +
            (tutorial.post_supply_gold ? ' Đã cấp hỗ trợ ' + tutorial.post_supply_gold + ' Vàng.' : ''), 'Chọn Nhà Chính'],
        done: ['Đã hoàn thành hướng dẫn phát triển làng và nhận ' + tutorial.village_reward_g + ' G.'],
    }[villageStep];
    const waiting = job ? ' · Còn ' + Math.max(0, job.finishes_at - villageState.server_time) + ' giây.' :
        villageStep === 'train_troops' && pendingBarrack && !barrack ? ' Nhà lính đang xây.' :
        villageStep === 'train_troops' && training ? ' Quân đang huấn luyện.' : '';
    element('tutorial-step').textContent = goal ? goal[0] + waiting : messages[stage];
    const button = element('tutorial-village-action');
    button.hidden = !goal?.[1];
    button.textContent = job || (villageStep === 'train_troops' && pendingBarrack && !barrack) ? 'Xem việc thợ đang làm' : goal?.[1] ?? '';
    element('tutorial-place').hidden = stage !== 'place_cannon';
    element('tutorial-defend').hidden = stage !== 'defense_ready';
    element('tutorial-defend').disabled = tutorialBusy;
    element('tutorial-counter').hidden = stage !== 'counterattack';
    element('tutorial-wave').hidden = !tutorialWave || !['defending', 'counterattack'].includes(stage);
    if (!element('tutorial-wave').hidden) {
        const seconds = Math.ceil((tutorialWave.duration_ms - tutorialWave.elapsed_ms) / 1000);
        element('tutorial-wave-status').textContent = tutorialWave.finished
            ? (tutorialWave.repelled ? 'Đã đẩy lùi bot.' : 'Đợt thủ làng đã kết thúc.')
            : 'Còn ' + seconds + ' giây · Bot còn trên bản đồ: ' + tutorialWave.units.length;
        drawMap(element('tutorial-map'), tutorialWave);
    }
}

async function loadTutorial(start = false) {
    if (!villageState?.tutorial || tutorialBusy) return;
    tutorialBusy = true;
    const owner = tutorialGeneration;
    const baseId = villageState.id;
    renderTutorial();
    try {
        const { tutorial, defense } = await api(start ? 'tutorial/defense' : 'tutorial', start ? {} : undefined);
        if (!villageState || villageState.id !== baseId || owner !== tutorialGeneration) return;
        tutorialWave = defense;
        if (villageState.tutorial.stage !== 'complete') villageState.tutorial = tutorial;
        element('tutorial-error').textContent = '';
    } catch (error) {
        if (owner === tutorialGeneration) element('tutorial-error').textContent = error.message;
    } finally {
        if (owner === tutorialGeneration) {
            tutorialBusy = false;
            renderTutorial();
        }
    }
}

function suggestTutorialTile(config) {
    if (!config) return;
    let placement;
    for (let y = 0; y <= villageState.map_height - config.height; y++) {
        for (let x = 0; x <= villageState.map_width - config.width; x++) {
            const distance = Math.abs(x - 16) + Math.abs(y - 17);
            if (placement && distance >= placement.distance) continue;
            const occupied = villageState.objects.some((o) => x < o.tile_x + o.width && x + config.width > o.tile_x &&
                y < o.tile_y + o.height && y + config.height > o.tile_y);
            if (!occupied) placement = { x, y, distance };
        }
    }
    if (placement) {
        element('tile-x').value = placement.x;
        element('tile-y').value = placement.y;
    }
}

function focusTutorialControl(id) {
    const control = element(id);
    control.scrollIntoView({ block: 'center' });
    control.focus({ preventScroll: true });
}

function chooseTutorialBuilding(code) {
    const option = element('build-choice');
    if ([...option.options].some((row) => row.value === code)) {
        option.value = code;
        suggestTutorialTile(catalog.find((row) => row.code === code && row.level === 1));
    }
    renderActions();
    focusTutorialControl('build-choice');
}

element('tutorial-place').addEventListener('click', () => chooseTutorialBuilding('DEF_1'));
element('tutorial-village-action').addEventListener('click', () => {
    const stage = villageState?.tutorial?.post_stage;
    if (stage === 'buy_builder') {
        suggestTutorialTile(catalog.find((row) => row.code === 'BDH_1' && row.level === 1));
        renderActions();
        focusTutorialControl('buy-builder');
        return;
    }
    const code = { build_gold_storage: 'STO_1', build_elixir_storage: 'STO_2', upgrade_hall: 'TOW_1', train_troops: 'BAR_1' }[stage];
    const object = villageState.objects.find((row) => row.code === code);
    if (object?.job_action && (stage !== 'train_troops' || object.job_action === 'build')) {
        element('finish-choice').value = object.id;
        renderBuilderTools();
        focusTutorialControl('finish-choice');
        return;
    }
    if (stage === 'upgrade_hall' && object) {
        element('object-choice').value = object.id;
        renderActions();
        focusTutorialControl('object-choice');
        return;
    }
    if (stage === 'train_troops' && object) {
        element('production-action').value = 'train';
        element('production-quantity').value = 1;
        renderProduction();
        const option = villageState.production.options.find((row) => row.action === 'train' && row.code === 'ARM_1');
        if (option) element('production-option').value = productionKey(option);
        renderProduction();
        focusTutorialControl('production-option');
        return;
    }
    if (code) chooseTutorialBuilding(code);
});

element('tutorial-defend').addEventListener('click', () => loadTutorial(true));
element('tutorial-counter').addEventListener('click', () => {
    element('pve-army').value = 'trial';
    element('pve').scrollIntoView();
    element('pve-start').focus({ preventScroll: true });
});
setInterval(() => {
    if (!document.hidden && villageState?.tutorial?.stage === 'defending') loadTutorial();
}, 600);

function renderChoices(select, values, placeholder) {
    const options = JSON.stringify(values);
    if (select.dataset.options === options) return;
    const selected = select.value;
    select.replaceChildren(new Option(placeholder, ''), ...values.map(([value, label]) => new Option(label, value)));
    select.dataset.options = options;
    if ([...select.options].some((option) => option.value === selected)) select.value = selected;
}

function describeCost(config) {
    const cost = ['gold', 'elixir', 'dark_elixir']
        .filter((key) => config[key] > 0)
        .map((key) => config[key] + ' ' + resources[key].toLowerCase());
    if (config.uranium > 0) cost.push(config.uranium + ' Uranium');
    return [...cost, config.build_time + ' giây'].join(' · ');
}

function renderActions() {
    if (!villageState) return;
    const object = villageState.objects.find((row) => row.id === Number(element('object-choice').value));
    const next = object && catalog.find((row) => row.code === object.code && row.level === object.level + 1);
    const readers = object?.collectible;
    const free = villageState.builders.filter((builder) => builder.object_id === null).length;
    const details = [];
    if (readers) details.push('Có thể thu ' + readers.amount + ' ' + resources[readers.resource]?.toLowerCase());
    if (next) details.push('Cấp ' + next.level + ': ' + describeCost(next));
    element('object-detail').textContent = details.join(' · ');
    const jobTimes = villageState.builders.filter((builder) => builder.finishes_at)
        .map((builder) => Math.max(0, builder.finishes_at - villageState.server_time) + ' giây');
    element('workers').textContent = 'Thợ rảnh ' + free + '/' + villageState.builders.length +
        (jobTimes.length ? ' · Còn ' + jobTimes.join(', ') : '');
    element('collect').disabled = changing || !readers?.amount;
    element('upgrade').disabled = changing || !next || !free || !!object?.job_action;
    element('move').disabled = changing || !object || !!object.job_action;
    element('build').disabled = changing || !free || !element('build-choice').value;
    drawGrid(object?.id);
}

function drawGrid(selectedId) {
    const canvas = element('village-map');
    const ctx = canvas.getContext('2d');
    const width = canvas.width / villageState.map_width;
    const height = canvas.height / villageState.map_height;
    ctx.fillStyle = '#40583e';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.strokeStyle = '#8ba68435';
    ctx.beginPath();
    for (let x = 0; x <= villageState.map_width; x++) {
        ctx.moveTo(x * width, 0);
        ctx.lineTo(x * width, canvas.height);
    }
    for (let y = 0; y <= villageState.map_height; y++) {
        ctx.moveTo(0, y * height);
        ctx.lineTo(canvas.width, y * height);
    }
    ctx.stroke();
    for (const object of villageState.objects) {
        ctx.fillStyle = object.id === selectedId ? '#f4d58e' : object.job_action ? '#9a734c' :
            object.category === 'obstacle' ? '#263b30' : '#a8ad7a';
        ctx.fillRect(object.tile_x * width + 1, object.tile_y * height + 1,
            object.width * width - 2, object.height * height - 2);
    }
    const x = Number(element('tile-x').value);
    const y = Number(element('tile-y').value);
    ctx.strokeStyle = '#ffffff';
    ctx.strokeRect(x * width + 1, y * height + 1, width - 2, height - 2);
}

async function change(action) {
    if (changing) return;
    const command = { action };
    if (action === 'build') command.code = element('build-choice').value;
    else command.object_id = Number(element('object-choice').value);
    if (action === 'build' || action === 'move') {
        if (!element('village-form').reportValidity()) return;
        command.x = Number(element('tile-x').value);
        command.y = Number(element('tile-y').value);
    }
    await sendCommand(command);
}

async function sendCommand(command) {
    if (changing) return;
    const action = command.action;
    const encoded = JSON.stringify(command);
    if (pendingCommand?.encoded !== encoded) pendingCommand = { encoded, key: crypto.randomUUID() };
    changing = true;
    refreshVersion++;
    renderActions();
    renderProduction();
    renderOnboarding();
    renderBuilderTools();
    events.render(villageState.timed_objectives, changing);
    const claim = action === 'claim_objective';
    const notify = claim ? onboardingMessage : action === 'claim_timed' ? timedMessage : toolActions.includes(action) ? toolsMessage : statusMessage;
    try {
        const { result, village } = await api(claim ? 'onboarding/claim' : 'village/action', command, pendingCommand.key);
        pendingCommand = undefined;
        if (action === 'quote_finish') finishQuote = result;
        if (action === 'quick_finish') finishQuote = undefined;
        renderVillage(village);
        if (['build', 'move', 'upgrade', 'buy_builder'].includes(action) && result.object_id) {
            element('object-choice').value = result.object_id;
        }
        const messages = {
            collect: 'Đã thu ' + result.amount + ' ' + resources[result.resource]?.toLowerCase() + '.',
            build: 'Đã đặt công trình.',
            move: 'Đã di chuyển công trình.',
            upgrade: 'Đã đặt lịch nâng cấp.',
            train: 'Đã thêm quân vào hàng huấn luyện.',
            brew: 'Đã thêm phép vào hàng chế.',
            research: 'Đã bắt đầu nghiên cứu.',
            claim_timed: result.already_claimed ? 'Bạn đã nhận thưởng nhiệm vụ này.' : 'Đã nhận thưởng nhiệm vụ.',
            claim_objective: result.already_claimed ? 'Bạn đã nhận thưởng nhiệm vụ này.' : 'Đã nhận thưởng nhiệm vụ.',
            starter_items: result.already_granted ? 'Bạn đã nhận túi khởi đầu.' : 'Đã thêm hai túi vào kho vật phẩm.',
            use_item: 'Đã sử dụng vật phẩm.',
            clear: 'Thợ đang dọn chướng ngại.',
            claim_obstacle: result.already_claimed ? 'Bạn đã nhận thưởng này.' : 'Đã nhận thưởng dọn chướng ngại.',
            buy_builder: 'Đã đặt Nhà Thợ Xây và mở thêm một thợ.',
            quote_finish: 'Kiểm tra giá bên trên rồi xác nhận dùng G.',
            quick_finish: 'Đã hoàn thành việc thợ xây.',
        };
        notify(messages[action]);
    } catch (error) {
        if (error.status && error.status < 500) pendingCommand = undefined;
        notify(error.message, true);
    } finally {
        changing = false;
        renderActions();
        renderProduction();
        renderOnboarding();
        renderBuilderTools();
        events.render(villageState?.timed_objectives, changing);
    }
}

function toolsMessage(message, error = false) {
    const status = element('tools-status');
    status.textContent = message;
    status.classList.toggle('error', error);
}

function renderToolList(id, items, placeholder) {
    const list = element(id);
    const signature = JSON.stringify(items);
    if (list.dataset.signature === signature) return;
    list.dataset.signature = signature;
    const rows = items.length ? items : [{ label: placeholder }];
    list.replaceChildren(...rows.map((item) => {
        const row = document.createElement('li');
        row.append(document.createTextNode(item.label));
        if (item.action) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = item.button;
            button.disabled = item.disabled;
            button.addEventListener('click', () => sendCommand(item.action));
            row.append(button);
        }
        return row;
    }));
}

function renderBuilderTools() {
    if (!villageState) return;
    const tools = villageState.builder_tools;
    const items = villageState.items;
    const selected = element('obstacle-choice');
    renderChoices(selected, villageState.objects.filter((object) => object.category === 'obstacle').map((object) => [
        object.id, object.code + ' · (' + object.tile_x + ', ' + object.tile_y + ')' + (object.job_action ? ' · đang dọn' : ''),
    ]), 'Chọn chướng ngại');
    const obstacle = villageState.objects.find((object) => object.id === Number(selected.value));
    const data = obstacle && catalog.find((entry) => entry.category === 'obstacle' && entry.code === obstacle.code && entry.level === obstacle.level);
    const free = villageState.builders.some((builder) => builder.object_id === null);
    element('obstacle-cost').textContent = data ? 'Dọn: ' + describeCost(data) : '';
    element('clear-obstacle').disabled = changing || !free || !obstacle || !!obstacle.job_action;
    const offer = tools.offer;
    element('builder-offer').textContent = offer
        ? 'Thợ thứ ' + offer.slot + ' · ' + offer.price_g + ' G. Đặt móng bằng tọa độ X/Y của lưới làng.'
        : 'Đã có đủ 5 thợ xây.';
    element('buy-builder').disabled = changing || !offer || villageState.premium_g < offer.price_g;
    element('starter-items').disabled = changing || items.starter_granted;
    element('starter-items').textContent = items.starter_granted ? 'Đã nhận túi khởi đầu' : 'Nhận túi vật phẩm khởi đầu';
    element('clear-experience').textContent = 'Kinh nghiệm dọn vật cản: ' + tools.clear_experience;
    renderToolList('village-items', items.entries.map((item) => ({
        label: item.name + ' ×' + item.quantity + ' · +' + item.amount + ' ' + resources[item.resource] + (item.expired ? ' · hết hạn' : ''),
        action: { action: 'use_item', item_id: item.id },
        button: 'Sử dụng',
        disabled: changing || item.expired,
    })), 'Kho vật phẩm đang trống.');
    renderToolList('clear-rewards', tools.clear_rewards.map((reward) => ({
        label: reward.obstacle_code + ' · ' + rewardLine({ ...(reward.elixir_reward ? { elixir: reward.elixir_reward } : {}),
            ...(reward.dark_elixir_reward ? { dark_elixir: reward.dark_elixir_reward } : {}) }),
        action: { action: 'claim_obstacle', object_id: reward.object_id },
        button: 'Nhận thưởng',
        disabled: changing,
    })), 'Không có thưởng chờ nhận.');
    const active = villageState.builders.filter((builder) => builder.object_id !== null);
    const jobChoice = element('finish-choice');
    renderChoices(jobChoice, active.map((builder) => {
        const object = villageState.objects.find((row) => row.id === builder.object_id);
        return [builder.object_id, ({ build: 'Xây', upgrade: 'Nâng cấp', clear: 'Dọn' })[builder.action] + ' ' +
            (names[object?.code] ?? object?.code ?? ('#' + builder.object_id))];
    }), 'Chọn việc thợ đang làm');
    const selectedJob = Number(jobChoice.value);
    element('quote-finish').disabled = changing || !selectedJob;
    const matches = finishQuote && finishQuote.object_id === selectedJob && active.some((builder) => builder.object_id === selectedJob);
    const current = matches && finishQuote.expires_at > villageState.server_time;
    element('quick-finish').hidden = !matches;
    element('quick-finish').disabled = changing || !current || villageState.premium_g < (finishQuote?.price_g ?? 0);
    element('finish-price').textContent = matches ? current ?
        'Báo giá ' + finishQuote.price_g + ' G · còn tối đa ' + (finishQuote.expires_at - villageState.server_time) + ' giây.' :
        'Báo giá đã hết hạn.' : '';
}

element('starter-items').addEventListener('click', () => sendCommand({ action: 'starter_items' }));
element('obstacle-choice').addEventListener('change', renderBuilderTools);
element('finish-choice').addEventListener('change', renderBuilderTools);
element('clear-obstacle').addEventListener('click', () => sendCommand({
    action: 'clear', object_id: Number(element('obstacle-choice').value),
}));
element('buy-builder').addEventListener('click', () => {
    if (!element('village-form').reportValidity()) return;
    sendCommand({
        action: 'buy_builder', slot: villageState.builder_tools.offer.slot,
        x: Number(element('tile-x').value), y: Number(element('tile-y').value),
    });
});
element('quote-finish').addEventListener('click', () => sendCommand({
    action: 'quote_finish', object_id: Number(element('finish-choice').value),
}));
element('quick-finish').addEventListener('click', () => {
    if (finishQuote) sendCommand({ action: 'quick_finish', quote: finishQuote.quote });
});

function timedMessage(message, error = false) {
    const status = element('timed-status');
    status.textContent = message;
    status.classList.toggle('error', error);
}

function onboardingMessage(message, error = false) {
    const status = element('onboarding-status');
    status.textContent = message;
    status.classList.toggle('error', error);
}

function rewardLine(reward) {
    return Object.entries(reward).map(([key, amount]) => amount + ' ' + (resources[key] ?? key)).join(' · ');
}

function renderOnboarding() {
    if (!villageState) return;
    const steps = villageState.onboarding.steps;
    const list = element('onboarding-list');
    const signature = JSON.stringify([steps, changing]);
    if (list.dataset.signature === signature) return;
    list.dataset.signature = signature;
    const claimed = steps.filter((step) => step.claimed_at).length;
    element('onboarding-progress').textContent = 'Đã nhận ' + claimed + '/' + steps.length + ' phần thưởng.';
    list.replaceChildren(...steps.map((step) => {
        const card = document.createElement('li');
        const title = document.createElement('h3');
        const detail = document.createElement('p');
        const reward = document.createElement('p');
        const progress = document.createElement('small');
        const button = document.createElement('button');
        title.textContent = step.title;
        detail.textContent = step.detail;
        reward.textContent = 'Thưởng ' + rewardLine(step.reward);
        progress.textContent = step.claimed_at ? 'Đã nhận' :
            !step.unlocked ? 'Nhận thưởng bước trước để mở' :
            !step.completed_at ? 'Tiến độ ' + step.current_count + '/' + step.target_count :
            !step.claimable ? 'Cần thêm chỗ chứa: ' + rewardLine(step.missing_room) : 'Hoàn thành';
        button.type = 'button';
        button.textContent = 'Nhận thưởng';
        button.dataset.objectiveId = step.id;
        button.disabled = changing || !step.claimable;
        if (step.claimed_at) button.hidden = true;
        card.append(title, detail, reward, progress, button);
        return card;
    }));
}

element('onboarding-list').addEventListener('click', (event) => {
    const button = event.target.closest('[data-objective-id]');
    if (button && !button.disabled) sendCommand({ action: 'claim_objective', objective_id: Number(button.dataset.objectiveId) });
});

function productionKey(option) {
    return [option.action, option.facility_id, option.category, option.code].join(':');
}

function renderProduction() {
    if (!villageState) return;
    const state = villageState.production;
    const action = element('production-action').value;
    const options = state.options.filter((option) => option.action === action);
    const descriptions = {
        train: 'Cần Nhà lính đã hoàn thành và trại quân còn chỗ.',
        brew: 'Cần Nhà phép đã hoàn thành và đủ cấp.',
        research: 'Cần Phòng thí nghiệm và cơ sở mở khóa đơn vị hoặc phép.',
    };
    const input = element('production-quantity');
    if (action === 'research') input.value = 1;
    input.disabled = action === 'research';
    renderChoices(element('production-option'), options.map((option) => [
        productionKey(option),
        (armyNames[option.code] ?? option.code) + ' · cấp ' + option.level + ' · cơ sở #' + option.facility_id,
    ]), 'Chọn mục');
    const option = options.find((item) => productionKey(item) === element('production-option').value);
    const quantity = Number(input.value) || 1;
    const detail = option ? [
        ...Object.entries(option.cost).filter(([, amount]) => amount > 0)
            .map(([key, amount]) => amount * quantity + ' ' + resources[key].toLowerCase()),
        option.seconds * quantity + ' giây',
        ...(option.space ? [option.space * quantity + ' chỗ'] : []),
    ].join(' · ') : descriptions[action];
    element('production-detail').textContent = detail;
    element('production-submit').disabled = changing || !option;
    element('production-capacity').textContent =
        'Quân ' + state.occupied.troop + '/' + state.capacity.troop + ' · Chờ ' + state.reserved.troop +
        ' | Phép ' + state.occupied.spell + '/' + state.capacity.spell + ' · Chờ ' + state.reserved.spell;
    element('inventory').textContent = state.inventory.length ? state.inventory.map((item) =>
        (armyNames[item.code] ?? item.code) + ' cấp ' + item.level + ' ×' + item.quantity).join(' · ') : 'Kho chưa có quân hoặc phép.';
    element('research-levels').textContent = state.research.length ? 'Đã nghiên cứu: ' + state.research.map((item) =>
        (armyNames[item.code] ?? item.code) + ' cấp ' + item.level).join(' · ') : '';
    element('production-jobs').replaceChildren(...state.jobs.map((job) => {
        const item = document.createElement('li');
        const seconds = Math.max(0, job.finishes_at - villageState.server_time);
        item.textContent = productionNames[job.action] + ' ' + (armyNames[job.code] ?? job.code) +
            ' cấp ' + job.level + ' ×' + job.quantity + ' · còn ' + seconds + ' giây';
        return item;
    }));
}

element('production-form').addEventListener('input', renderProduction);
element('production-form').addEventListener('submit', (event) => {
    event.preventDefault();
    const option = villageState?.production.options.find((item) => productionKey(item) === element('production-option').value);
    if (!option) return;
    sendCommand({
        action: option.action, category: option.category, code: option.code, facility_id: option.facility_id,
        quantity: option.action === 'research' ? 1 : Number(element('production-quantity').value),
    });
});

element('village-form').addEventListener('submit', (event) => event.preventDefault());
element('village-form').addEventListener('change', renderActions);
for (const action of ['collect', 'build', 'move', 'upgrade']) {
    element(action).addEventListener('click', () => change(action));
}
element('village-map').addEventListener('click', (event) => {
    if (!villageState) return;
    const rect = element('village-map').getBoundingClientRect();
    const x = Math.floor((event.clientX - rect.left) / rect.width * villageState.map_width);
    const y = Math.floor((event.clientY - rect.top) / rect.height * villageState.map_height);
    element('tile-x').value = x;
    element('tile-y').value = y;
    const object = villageState.objects.find((row) =>
        x >= row.tile_x && x < row.tile_x + row.width && y >= row.tile_y && y < row.tile_y + row.height);
    if (object?.category === 'building') element('object-choice').value = object.id;
    if (object?.category === 'obstacle') element('obstacle-choice').value = object.id;
    renderActions();
    renderBuilderTools();
});

setInterval(async () => {
    if (!villageState || changing) return;
    const version = refreshVersion;
    try {
        const { village } = await api('village');
        if (villageState && !changing && version === refreshVersion && village.server_time >= villageState.server_time) {
            renderVillage(village);
        }
    } catch {
        // An action or a page reload provides a visible error if the outage persists.
    }
}, 5000);

async function refreshVillageAfterBattle() {
    if (!villageState) return;
    const version = refreshVersion;
    try {
        const { village } = await api('village');
        if (villageState && !changing && version === refreshVersion) renderVillage(village);
    } catch (error) {
        if (villageState && version === refreshVersion) statusMessage(error.message, true);
    }
}
const pve = createBattlePanel(api, refreshVillageAfterBattle);
const raid = createBattlePanel(api, refreshVillageAfterBattle, 'raid');
const war = createBattlePanel(api, refreshVillageAfterBattle, 'war');
const uranium = createUraniumPanel(api, refreshVillageAfterBattle);
const clan = createClanPanel(api, () => {
    war.refresh();
    uranium.refresh();
});
const events = createEventsPanel({ api, sendCommand, refresh: refreshVillageAfterBattle, rewardLine });

element('login-tab').addEventListener('click', () => selectMode('login'));
element('register-tab').addEventListener('click', () => selectMode('register'));
form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submit.disabled = true;
    const credentials = Object.fromEntries(new FormData(form));
    statusMessage('Đang mở làng…');
    try {
        const { account } = await api('auth/' + mode, credentials);
        await openVillage(account);
        form.reset();
    } catch (error) {
        statusMessage(error.message, true);
    } finally {
        submit.disabled = false;
    }
});

element('logout').addEventListener('click', async () => {
    const logout = element('logout');
    logout.disabled = true;
    try {
        await api('auth/logout', {});
        villageState = undefined;
        tutorialGeneration++;
        tutorialBusy = false;
        tutorialWave = undefined;
        element('tutorial-error').textContent = '';
        renderTutorial();
        pve.close();
        raid.close();
        war.close();
        clan.close();
        uranium.close();
        events.close();
        timedMessage('');
        onboardingMessage('');
        toolsMessage('');
        finishQuote = undefined;
        pendingCommand = undefined;
        refreshVersion++;
        element('identity').hidden = true;
        element('village').hidden = true;
        element('entrance').hidden = false;
        selectMode('login');
        element('username').focus();
    } catch (error) {
        statusMessage(error.message, true);
    } finally {
        logout.disabled = false;
    }
});

submit.disabled = true;
try {
    const { account } = await api('me');
    await openVillage(account);
} catch (error) {
    statusMessage(error.status === 401 ? '' : error.message, error.status !== 401);
} finally {
    submit.disabled = false;
}
