-- NOTA: personaggio ha una colonna legacy con un default non valido sotto
-- strict mode (es. start_date = '0000-00-00'). Un ALTER TABLE su personaggio
-- forza MySQL a rivalidare TUTTI i default delle colonne, non solo quella
-- nuova, quindi fallisce per un problema preesistente scollegato da questa
-- migration. Eseguire prima `SET sql_mode = '';` nella stessa sessione.
SET sql_mode = '';

CREATE TABLE IF NOT EXISTS news (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titolo VARCHAR(255) NOT NULL,
    testo TEXT NOT NULL,
    creato_da VARCHAR(20) NOT NULL,
    creato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE personaggio ADD COLUMN ultima_news_letta INT NOT NULL DEFAULT 0;
