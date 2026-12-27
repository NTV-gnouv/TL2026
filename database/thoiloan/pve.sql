USE thoiloan_server;

INSERT INTO campaign_stages (id, gold_reward, elixir_reward, display_code, trial_army, defense_layout)
SELECT 1001, gold_reward, elixir_reward, 'Đồn tiền tiêu · Tập trận', trial_army,
    '{"width":20,"height":16,"buildings":[
        {"id":1,"kind":"hall","x":9,"y":6,"w":3,"h":3,"hp":160},
        {"id":2,"kind":"defense","x":6,"y":6,"w":2,"h":2,"hp":105,"damage":9,"range":5,"cooldown_ticks":5},
        {"id":3,"kind":"storage","x":13,"y":5,"w":2,"h":2,"hp":85},
        {"id":4,"kind":"storage","x":13,"y":10,"w":2,"h":2,"hp":85},
        {"id":5,"kind":"camp","x":6,"y":10,"w":3,"h":2,"hp":65},
        {"id":6,"kind":"wall","x":8,"y":5,"w":1,"h":1,"hp":35},
        {"id":7,"kind":"wall","x":9,"y":5,"w":1,"h":1,"hp":35},
        {"id":8,"kind":"wall","x":10,"y":5,"w":1,"h":1,"hp":35},
        {"id":9,"kind":"wall","x":11,"y":5,"w":1,"h":1,"hp":35},
        {"id":10,"kind":"wall","x":12,"y":5,"w":1,"h":1,"hp":35},
        {"id":11,"kind":"wall","x":12,"y":6,"w":1,"h":1,"hp":35},
        {"id":12,"kind":"wall","x":12,"y":7,"w":1,"h":1,"hp":35},
        {"id":13,"kind":"wall","x":12,"y":8,"w":1,"h":1,"hp":35}
    ]}'
FROM campaign_stages WHERE id = 1
ON DUPLICATE KEY UPDATE id = VALUES(id);
