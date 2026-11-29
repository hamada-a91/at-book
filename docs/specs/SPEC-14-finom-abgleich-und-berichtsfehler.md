# SPEC-14 – Finom-Abgleich, Entwürfe und Berichtsfehler

**Status:** lokal umgesetzt · **Priorität:** hoch · **Bezug:** [Buchungslogik](SPEC-04-buchungslogik.md), [Berichte](SPEC-11A-berichte-exporte.md), [Bankabgleich](SPEC-12-bankabgleich-import.md), [Zahlungs-Ledger](SPEC-13-offene-posten-teilzahlungen.md)

## Befunde aus dem Finom-Abgleich

- Die Banking-Liste enthält alle 79 Zeilen des geprüften Auszugs. Einzahlungen betragen 2.078,32 €, Auszahlungen 1.978,96 € und die Nettobewegung beträgt +99,36 €. Das verknüpfte Sachkonto zeigt 99,36 €. Die Bankkonten-Karte zeigt 0,00 €.
- Vom 01.01. bis 26.11.2026 zeigt die EÜR 1.010,00 € Einnahmen, 10,41 € Ausgaben und 999,59 € Ergebnis. Die Herleitung führt fünf alte Vorsteuerzeilen auf, obwohl die Korrekturen Konto 1576 auf null ausgeglichen haben. Der Übertragungsbogen ist durch ein fehlendes Mapping gesperrt.
- Die BWA zeigt für denselben Zeitraum −536,39 € und meldet zwei aktive GuV-Konten ohne Zuordnung. Die Klassifizierung dieser Konten und die Vollständigkeit des Betriebsergebnisses sind zu prüfen. Die Bankwerte für den Vergleich stehen in der folgenden Kontrollrechnung.
- Der Mandant ist in at-book als Kleinunternehmer (§ 19 UStG) konfiguriert. Eine vom Nutzer als versehentlich bestätigte Verkaufsbuchung steht im Journal als Entwurf. Sie enthält 50,00 € Soll sowie 42,02 € und 7,98 € Haben. Die 7,98 € erscheinen im Saldo von Konto 1776. Der Entwurf gehört unabhängig von der steuerlichen Behandlung aus dem wirksamen Saldo ausgeschlossen. Im Journal fehlt eine Aktion zum Verwerfen.
- Zwei gültige Finom-Abbuchungen mit demselben Datum, Betrag von 5,94 €, Händler und Zweck unterschieden sich nur im Zeitstempel. Der Import übersprang eine davon. Sie wurde über einen gezielten Nachtrag ergänzt.

## Kontrollrechnung für 01.01. bis 26.11.2026

| Schritt ab Finom-Nettobewegung | Änderung | Zwischensumme |
|---|---:|---:|
| 73 CSV-Zeilen mit 1.968,32 € Einzahlungen und 1.959,35 € Auszahlungen | | +8,97 € |
| Vier Privateinlagen herausrechnen | −900,00 € | −891,03 € |
| Google-Prüfgutschrift herausrechnen | −0,09 € | −891,12 € |
| Vier rückzahlbare Stripe-Testzahlungen auf Konto 1202 herausrechnen | +35,96 € | **−855,16 €** |
| Zusätzlich die Zahlung an die Bundeskasse aus dem Vergleich ausklammern | +290,00 € | **−565,16 €** |

Die Kontrollrechnung behandelt die Stripe-Testzahlungen nach der bestätigten erwarteten Rückzahlung als Umbuchungen. Tatsächliche Stripe-Gebühren werden erst mit belegtem Betrag berücksichtigt. Der Nutzer hat die Zahlung an die Bundeskasse vom 22.07.2026 über 290,00 € als Anmeldegebühr für den Markenschutz von BieneB bestätigt. Sie ist in at-book als Aufwand auf Konto 4950 gebucht und in der Basisvariante enthalten. Die zweite Variante bleibt ein technischer Vergleichswert.

Der Nutzer hat die beiden Altaj-Eingänge über je 26,14 € als Rückzahlung der konkret ausgelegten Microsoft-Abos bestätigt. In der Kontrollrechnung werden sie wie die Vistaprint-Gutschrift über 5,95 € mit dem betreffenden Aufwand verrechnet. Ein Beleg über eine Weiterberechnung mit abweichender Behandlung erfordert eine eigene Zuordnung.

| Sollwerte des CSV-Testfalls | Bundeskasse als betrieblicher Aufwand im Testfall | Bundeskasse außerhalb des betrieblichen Testfalls |
|---|---:|---:|
| Fünf Kundenzahlungen | 1.010,00 € | 1.010,00 € |
| Zahlungen für Aufwand vor Erstattungen | 1.923,39 € | 1.633,39 € |
| Aufwandserstattungen | 58,23 € | 58,23 € |
| Nettoaufwand | 1.865,16 € | 1.575,16 € |
| Ergebnis auf Zahlungsbasis | **−855,16 €** | **−565,16 €** |

Die Sollwerte gelten für einen Testbestand mit den ausdrücklich genannten Zuordnungen und den erfassten Bankbewegungen. Die produktive EÜR kann weitere belegte Vorgänge, andere Zahlungskonten und steuerliche Korrekturen enthalten. Die BWA stimmt mit den wirksamen Journalbewegungen ab. Unterschiede zwischen BWA und Zahlungsübersicht werden begründet.

## A1 – Buchungsentwurf verwerfen

Das Journal bietet für manuelle, ungebuchte Entwürfe in der Liste und in den Details „Entwurf verwerfen“ an. Die Aktion protokolliert Entwurf, Zeitpunkt und handelnde Person und nimmt den Entwurf aus der Liste buchbarer Entwürfe. Er bleibt im Verlauf nachvollziehbar. Für festgeschriebene Buchungen gilt weiterhin die Generalumkehr.

**Abnahme**

- Der Beispielentwurf lässt sich verwerfen, ohne ihn vorher zu buchen. Dabei entstehen weder Gegenbuchung noch Journalnummer, Zahlung oder offene Forderung.
- Ein verworfener Entwurf lässt sich weder einzeln noch über eine Sammelaktion festschreiben. Wiederholtes Verwerfen erzeugt keinen zweiten Vorgang. Gleichzeitiges Verwerfen und Festschreiben lässt höchstens einen Statusübergang zu.
- Die Aktion ist auf den aktuellen Mandanten und berechtigte Rollen begrenzt. Bei Entwürfen mit Dokument- oder Zahlungsbezug verhindert die Anwendung einen inkonsistenten Zustand und zeigt den zutreffenden Bearbeitungsweg an.

## A2 – Entwürfe aus wirksamen Sachkontensalden ausschließen

Kontenplan, Sachkonto-Details und Kontobewegungen verwenden für wirksame Salden dieselben Buchungsstatus. Berechnungen schließen Zeilen soft-gelöschter Journalbuchungen aus. Eine explizite Vorschau darf aktive Entwürfe anzeigen und kennzeichnet ihren Einfluss. Wirksame Original- und Stornobuchungen werden mit Buchungsdatum berücksichtigt, auch wenn das Original im Journal als storniert gekennzeichnet ist.

**Abnahme**

- Der Beispielentwurf trägt vor und nach dem Verwerfen 0,00 € zum wirksamen Saldo von Konto 1776 bei. Dasselbe gilt für seine Zeilen auf 1800 und 4930.
- Zeilen einer soft-gelöschten Journalbuchung verändern weder den Saldo noch die Summe der Bewegungen. Die Kontodetails lassen sich auch bei solchen Altdaten öffnen.
- Ein festgeschriebener Betrag von 7,98 € und sein Storno in derselben Periode ergeben 0,00 €. Liegt das Storno in einer späteren offenen Periode, bleibt der ursprüngliche Betrag bis zum Stornodatum im Saldo sichtbar.
- Kontenliste, Kontodetail und Standardbericht liefern für denselben Stichtag dieselben Salden.

## A3 – Bankkontosaldo und Auszugsbewegung nachvollziehbar anzeigen

Die Bankkonten-Karte zeigt den Buchsaldo des verknüpften Sachkontos zum selben Stichtag wie der Kontenplan. Wenn nur importierte Bewegungen vorliegen, zeigt die Oberfläche deren Zeitraum und Nettobewegung. Ein bestätigter Kontoauszugssaldo erhält eine eigene Quellen- und Datumsangabe.

**Abnahme**

- Bei insgesamt −1.978,96 € Auszahlungen und +2.078,32 € Einzahlungen lautet die Bewegung +99,36 €. Die Anzeige kennzeichnet den Anfangssaldo als unbekannt, wenn er fehlt.
- Mit einem festgeschriebenen Anfangssaldo von 200,00 € ergibt sich ohne weitere Bewegungen ein Buchsaldo von 299,36 €. Bankkonten-Karte und Sachkonto stimmen überein.
- Eine importierte, noch unzugeordnete Zahlung verändert die Auszugsbewegung sofort. Sie verändert den Buchsaldo erst mit der zugehörigen wirksamen Buchung. Mandanten, Bankkonten und Währungen bleiben getrennt.

## A4 – EÜR um direkte Bankbuchungen und wirksame Korrekturen ergänzen

Die EÜR berücksichtigt neben Zahlungen zu Rechnungen und Belegen auch zahlungswirksame direkte Bankkontierungen. Maßgeblich ist der Zahlungstag. Derselbe Vorgang wird genau einmal berücksichtigt. Die Herleitung zeigt das ursprüngliche Aufwands- oder Erlöskonto, die Zahlung und die zugehörigen wirksamen Korrekturen. Erfolgsneutrale Kontenbewegungen wie Privateinlagen und Umbuchungen bleiben außerhalb der Betriebseinnahmen und Betriebsausgaben. Fehlende Kontenzuordnungen benennen die betroffenen Konten und sperren den Übertragungsbogen weiterhin.

Bei Direktbelegen verwendet die EÜR das belegte Zahlungsdatum. Ist das Datum in Altdaten nicht gespeichert oder aus einem verknüpften Vorgang ableitbar, zeigt die App den Fall zur Prüfung an. Die Herleitung bleibt ohne Kontakt lesbar und verwendet dann beispielsweise Belegnummer und Belegtitel. Stornierte, verworfene und soft-gelöschte Belegbuchungen werden zusammen mit wirksamen Korrekturen und dem Zahlungsstatus geprüft. Eine tatsächliche Rückzahlung wird am Zahlungstag berücksichtigt.

**Abnahme**

- Ein zur Rechnung zugeordneter Eingang über 300,00 € erscheint einmal als Einnahme. Eine direkt gebuchte Microsoft-Abbuchung über 26,14 € und ihre Erstattung in derselben Periode vermindern in Summe die Liquidität um 0,00 € und ergeben netto 0,00 € Aufwand. Die Herleitung zeigt beide Bewegungen einzeln.
- Eine Privateinlage und eine Umbuchung auf ein Stripe-Verrechnungskonto verändern das EÜR-Ergebnis um 0,00 €. Eine dokumentierte Gebühr erscheint nach Zahlung auf dem gemappten Aufwandskonto.
- Fünf vollständig umgebuchte Vorsteuerbeträge von insgesamt 10,41 € verbleiben nach wirksamer Korrektur im selben Berichtszeitraum mit 0,00 € auf der Vorsteuerzeile. Der bezahlte Aufwand wird nach der korrigierten Kontierung berücksichtigt. Für historische Vorsteuerkorrekturen verwendet der Bericht eine eindeutige Rechnungsreferenz und einen exakten Abgleich von Vorsteuerkonto und Betrag. Die Herleitung nennt die Korrekturbuchung. Mehrdeutige Fälle sperren den Übertragungsbogen weiterhin.
- Der CSV-Testbestand ergibt je nach vorgegebener Einordnung der Bundeskasse die beiden oben ausgewiesenen Sollwerte. Die Herleitung weist die Erstattungen und den Ausschluss der erfolgsneutralen Bewegungen nachvollziehbar aus.
- Ein Direktbeleg mit Belegdatum 31.01. und belegtem Zahlungstag 02.02. erscheint im Februar. Ein bezahlter Beleg ohne Kontakt lässt sich anzeigen und exportieren. Eine aufgehobene Zahlung wird korrekt aus der Auswertung genommen. Eine echte Rückzahlung in einer Folgeperiode erscheint am Rückzahlungstag.
- Teilzahlungen, Periodengrenzen, aufgehobene Bankzuordnungen und erneute Zuordnung führen weder zu Doppelerfassung noch zum Verlust belegter Zahlungen. Vorschau und Export verwenden dieselbe Herleitung und dieselben Prüfsperren.

## A5 – Fehlende und unplausible BWA-Zuordnungen sichtbar machen

Die BWA liefert Kontonummer und Name unzugeordneter aktiver GuV-Konten bereits im API-Drilldown. Die Oberfläche zeigt diese Details in der Warnung an und ergänzt pro Konto die periodenbezogene Bewegung sowie die Auswirkung auf die Vollständigkeit. Die Zuordnung kann im bestehenden Mapping bearbeitet werden. Die BWA verwendet die Journaldaten des gewählten Zeitraums. Der Vergleich mit Finom berücksichtigt belegte Unterschiede zwischen Buchungs- und Zahlungsbasis.

**Abnahme**

- Zwei aktive unzugeordnete Konten erscheinen einzeln in der Warnung. Das Ergebnis wird als unvollständig gekennzeichnet.
- Ein Testfall mit 420,15 € Werbung und 5,95 € Erstattung ergibt nach Zuordnung zur Werbezeile 414,20 € Werbekosten. Bericht, Herleitung und Export stimmen überein.
- Nach vollständiger Zuordnung stimmen die BWA-Zeilen und das Betriebsergebnis mit den wirksamen GuV-Kontenbewegungen der Periode überein. Eine Zuordnung zählt kein Konto doppelt.

## A6 – Echte Mehrfachumsätze beim CSV-Import erhalten

Der geprüfte Finom-Export enthält keine stabile Bankreferenz. Der Import verwendet bei anderen Exporten eine stabile Bankreferenz, wenn sie vorhanden ist. Sonst berücksichtigt er die verfügbare Zeitpräzision. Bei vollständig identischen Zeilen derselben Zeitpräzision zählt der Import die Vorkommen innerhalb der Gruppe. Eine laufende Nummer innerhalb dieser Gruppe unterscheidet die Vorkommen beim Wiederimport. Die absolute CSV-Zeilennummer dient der Anzeige in der Vorschau. Mehrdeutige Überschneidungen meldet die Vorschau mit Zeilenzahl und Grund. Altdaten mit tagesgenauem Schlüssel bleiben abgleichbar.

Die Umsetzung umfasst eine Migration für die verfeinerte Importidentität und deren Eindeutigkeit. Sie erhält vorhandene öffentliche IDs und Zuordnungen. `BankTransactionTransformer`, Backup-Import und Roundtrip-Tests werden für die neuen Identitätsfelder angepasst. Altbackups ohne diese Felder bleiben einlesbar.

**Abnahme**

- Zwei Zeilen desselben Kontos mit identischem Kalendertag, Betrag, Händler und Zweck sowie den Uhrzeiten 08:09:57 und 08:10:02 werden beide importiert. Der erneute Import desselben Auszugs erzeugt 0 neue Zeilen.
- Zwei vollständig identische Zeilen derselben Sekunde in einem vollständigen Auszug bleiben als zwei Vorkommen erhalten. Ein erneuter Import mit geänderter Zeilenreihenfolge erzeugt 0 neue Zeilen. Lässt ein Teilauszug offen, welches Vorkommen gemeint ist, kennzeichnet die Vorschau den Fall zur Klärung.
- Ein überlappender Auszug importiert nur die fehlende Zeile. Beim Abgleich mit früheren tagesgenauen Datensätzen oder einem dokumentierten Nachtrag erzeugt das System keine dritte Buchung. Uneindeutige Fälle bleiben bis zur Klärung in der Vorschau sichtbar.
- Die Identität bleibt bei Backup und Wiederherstellung erhalten. Altbackups bleiben kompatibel. Zeitstempel und Verwendungszweck bleiben im Ursprungsformat nachvollziehbar.
