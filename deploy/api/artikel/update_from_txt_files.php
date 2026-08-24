<?php
header("Content-Type: application/json; charset=UTF-8");

$txt_dir = "../../../../../wlobs/";
// Secret token that must be provided by client
$secret_token = 'abc';

// Load database credentials
// (parse without sections)
$credentials = parse_ini_file($txt_dir . "config.ini");

// First of all, before doing anything, check if user provided the correct secret token:
$token_of_get = $_GET["token"] ?? die();
if ($token_of_get != $secret_token) {
  die();
}

// Go to the directory that contains the TXT files:
chdir($txt_dir);

// Verbindung herstellen
$conn = new mysqli(
    $credentials["dbhost"],
    $credentials["dbuser"],
    $credentials["dbpass"],
    $credentials["dbname"]
);
if ($conn->connect_error) {
    die(json_encode(["error" => "Connection failed: " . $conn->connect_error]));
}

// Transaktion starten
$conn->begin_transaction();

$sql = "DELETE FROM artikel;";
try {
    $conn->query($sql);
    echo json_encode(["info" => "Alte Daten erfolgreich gelöscht"]);
} catch (Exception $e) {
    $conn->rollback();
    $conn->close();
    die(json_encode(["error" => "Fehler beim Löschen: " . $e->getMessage()]));
}

function import_txt_file($conn, $file_path) {
    try {
        $file = fopen($file_path, "r");
        if (!$file) {
            die(json_encode(["error" => "Fehler beim Öffnen der CSV-Datei " . $file_path]));
        }

        $batch = [];
        $batchSize = 100; // 100 Zeilen pro Batch
        $rowCount = 0;
        $buffer = ''; // Puffer für mehrzeilige Einträge
        $lineNumber = 0;

        $query = "INSERT INTO artikel (typ, sortiment, lieferant_name, " .
            "artikel_nr, artikel_name, produktgruppen_name, " .
            "vk_preis, pfand, mwst_satz, " .
            "menge, einheit, herkunft) VALUES ";
        $query_on_duplicate =
            "ON DUPLICATE KEY UPDATE " .
            "typ = VALUES(typ), " .
            "sortiment = VALUES(sortiment), " .
            "artikel_name = VALUES(artikel_name), " .
            "produktgruppen_name = VALUES(produktgruppen_name), " .
            "vk_preis = VALUES(vk_preis), " .
            "pfand = VALUES(pfand), " .
            "mwst_satz = VALUES(mwst_satz), " .
            "menge = VALUES(menge), " .
            "einheit = VALUES(einheit), " .
            "herkunft = VALUES(herkunft)";

        while (($line = fgets($file)) !== false) {
            $lineNumber++;
            // Nur Zeilenumbruch (CR/LF) entfernen, keine anderen Leerzeichen!
            $line = str_replace(["\r\n", "\r"], "\n", $line);
            $line = rtrim($line, "\n");

            // Zeilenfortsetzung: Prüfe ob das letzte NON-WHITESPACE Zeichen ein "\"
            $trimmedLine = rtrim($line);
            if (!empty($trimmedLine) && substr($trimmedLine, -1) === '\\') {
                $buffer .= substr($trimmedLine, 0, -1); // "\ " entfernen
                continue;
            }

            // Pufferinhalt zur aktuellen Zeile hinzufügen
            if ($buffer !== '') {
                $line = $buffer . $line;
                $buffer = '';
            }

            // Leere Zeilen überspringen
            if (trim($line) === '') {
                continue;
            }

            // Zeile mit Tabulator parsen
            $data = str_getcsv($line, "\t");

            // DEBUG: Spaltenanzahl prüfen
            if (count($data) !== 12) {
                throw new Exception(
                    "Zeile $lineNumber hat " . count($data) . " Spalten (erwartet: 12). " .
                    "Inhalt: " . substr($line, 0, 300) . "..."
                );
            }

            // "\N" → NULL umwandeln
            $data = array_map(function($value) {
                return $value === '\N' ? null : $value;
            }, $data);

            // SQL-Werte generieren (NULL-Werte ohne Anführungszeichen)
            $values = [];
            foreach ($data as $value) {
                if ($value === null) {
                    $values[] = "NULL";
                } else {
                    $values[] = "'" . $conn->real_escape_string($value) . "'";
                }
            }

            $batch[] = "(" . implode(",", $values) . ")";
            $rowCount++;

            // Batch einfügen, wenn die Batch-Größe erreicht ist
            if (count($batch) >= $batchSize) {
                $sql = $query . implode(",", $batch) . $query_on_duplicate;
                if (!$conn->query($sql)) {
                    throw new Exception("Fehler beim Einfügen (Batch): " . $conn->error);
                }
                $batch = [];
            }
        }

        // Letzten Batch einfügen
        if (!empty($batch)) {
            $sql = $query . implode(",", $batch) . $query_on_duplicate;
            if (!$conn->query($sql)) {
                throw new Exception("Fehler beim Einfügen (letzter Batch): " . $conn->error);
            }
        }

        fclose($file);
        echo json_encode(["info" => "Erfolgreich $rowCount Zeilen aus '$file_path' importiert."]);
    } catch (Exception $e) {
        // Bei Fehler: Transaktion zurückrollen
        $conn->rollback();
        $conn->close();
        die(json_encode(["error" => "Fehler in '$file_path': " . $e->getMessage()]));
    }
}

import_txt_file($conn, "artikel_lm.txt");
import_txt_file($conn, "artikel_khw.txt");

// Transaktion abschließen
$conn->commit();
$conn->close();
?>