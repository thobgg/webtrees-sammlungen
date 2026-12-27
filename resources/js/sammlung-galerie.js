/**
 * Sammlungen – Galerie + Lightbox + Sidebar + Abgleich
 *
 * Erwartet vor dem Laden gesetzt:
 *   window.archivConfig = {
 *       toggleRoute:           '...',   // POST sammlung-medium
 *       renameRoute:           '...',   // POST datei-umbenennen
 *       csrf:                  '...',   // CSRF-Token
 *       individualUrlTemplate: '...',   // URL mit _XREF_ als Platzhalter
 *       texte:                 {...},   // übersetzte Oberflächentexte
 *   }
 *
 * JavaScript kann I18N::translate() nicht aufrufen. Alle Texte, die dieses
 * Skript zur Laufzeit einsetzt, kommen deshalb übersetzt aus `texte`; die
 * Vorgaben unten greifen nur, wenn die Seite sie nicht mitgibt.
 */

document.addEventListener('DOMContentLoaded', function () {
    const cfg = window.archivConfig || {};
    // Uebersetzte Texte aus der Konfiguration; faellt auf den englischen
    // Quelltext zurueck, falls die Seite sie nicht mitgibt.
    const T = Object.assign({
        beschreibungTitel: 'Description / title', personen: 'Individuals',
        leer: '(empty)', keine: '(none)', inExifUebernehmen: '→ copy into EXIF',
        undWeitere: '… and %s more', insgesamt: '… (%s in total)',
        speichern: 'Saving…', gespeichert: 'Saved',
        umbenennen: 'Renaming…', umbenannt: 'Renamed',
        fehler: 'Error', netzwerkfehler: 'Network error',
        vorderseite: 'Front side', rueckseite: 'Reverse side'
    }, cfg.texte || {});
    const platzhalter = (text, wert) => String(text).replace('%s', wert);
    const items = [...document.querySelectorAll('.archiv-gallery-item')];
    if (items.length === 0) return;

    let modal = null;
    let current = 0;

    const toggleRoute = cfg.toggleRoute || '';
    const renameRoute = cfg.renameRoute || '';
    const csrf = cfg.csrf || '';
    const img = document.getElementById('archiv-lb-img');
    const caption = document.getElementById('archiv-lb-caption');
    const meta = document.getElementById('archiv-lb-meta');
    const link = document.getElementById('archiv-lb-link');
    const fullsize = document.getElementById('archiv-lb-fullsize');
    const sidebar = document.getElementById('archiv-lb-sidebar');
    const editBtn = document.getElementById('archiv-lb-edit-btn');
    const status = document.getElementById('archiv-edit-status');
    const thumbstrip = document.getElementById('archiv-lb-thumbstrip');

    // Postkarten: welche Seite gerade zu sehen ist ('V' oder 'R').
    const wendenBtn = document.getElementById('archiv-lb-wenden');
    const wendenText = document.getElementById('archiv-lb-wenden-text');
    const transkription = document.getElementById('archiv-lb-transkription');
    const transkriptionText = document.getElementById('archiv-lb-transkription-text');
    let seite = 'V';

    // Gesichter: eine Ebene genau ueber dem Bild, mit Rahmen in Prozent.
    const bereicheEbene = document.getElementById('archiv-lb-bereiche');

    function postkarte() {
        const info = JSON.parse(items[current].dataset.info || '{}');
        return info.postkarte || null;
    }

    // Die Karte auf eine Seite legen: Bild, Original-Verweis, Transkription
    // neben der Rueckseite, Beschriftung der Schaltflaeche.
    function seiteZeigen(neu) {
        const pk = postkarte();
        const d = items[current].dataset;
        seite = (pk && pk.rueckseite && neu === 'R') ? 'R' : 'V';
        const hinten = seite === 'R';
        const bild = hinten ? pk.rueckseite : (pk ? pk.vorderseite : null);

        zoomZuruecksetzen();
        img.src = bild ? bild.full : d.full;
        drehungLaden();
        if (fullsize) fullsize.href = bild ? bild.original : (d.original || d.full);
        caption.textContent = d.title + (hinten ? '  ·  ' + T.rueckseite : '');

        if (wendenBtn) {
            wendenBtn.classList.toggle('d-none', !(pk && pk.rueckseite));
            if (wendenText) wendenText.textContent = hinten ? T.vorderseite : T.rueckseite;
        }
        if (transkription) {
            const text = hinten && pk ? (pk.transkription || '') : '';
            transkriptionText.textContent = text;
            transkription.classList.toggle('d-none', text === '');
        }
        bereicheZeigen();
    }

    // Die Gesichter des aktuellen Bildes. Bei Postkarten gehoeren sie zur
    // Vorderseite. Die Werte kommen links oben und normiert (0-1), schon
    // nach den Datenschutzregeln von webtrees gefiltert; url nur, wo die
    // Personenseite gezeigt werden darf.
    function bereicheZeigen() {
        if (!bereicheEbene) return;
        bereicheEbene.replaceChildren();
        if (seite !== 'V') return;
        const info = JSON.parse(items[current].dataset.info || '{}');
        (info.bereiche || [])
            .filter(b => String(b.typ || 'Face').toLowerCase() === 'face')
            .forEach(b => {
                const el = document.createElement(b.url ? 'a' : 'div');
                el.className = 'archiv-lb-bereich';
                el.style.left = (b.x * 100) + '%';
                el.style.top = (b.y * 100) + '%';
                el.style.width = (b.w * 100) + '%';
                el.style.height = (b.h * 100) + '%';
                if (b.url) el.href = b.url;
                if (b.name) {
                    const name = document.createElement('span');
                    name.className = 'archiv-lb-bereich-name';
                    name.textContent = b.name;
                    el.appendChild(name);
                    el.setAttribute('aria-label', b.name);
                }
                bereicheEbene.appendChild(el);
            });
        bereicheLage();
    }

    // Die Ebene deckt das Bild, wie es gerade dasteht: gleiche Box, gleiche
    // Verschiebung und Vergroesserung.
    function bereicheLage() {
        if (!bereicheEbene) return;
        bereicheEbene.style.left = img.offsetLeft + 'px';
        bereicheEbene.style.top = img.offsetTop + 'px';
        bereicheEbene.style.width = img.offsetWidth + 'px';
        bereicheEbene.style.height = img.offsetHeight + 'px';
        bereicheEbene.style.transition = img.style.transition;
        bereicheEbene.style.transform = img.style.transform;
    }
    img.addEventListener('load', bereicheLage);
    window.addEventListener('resize', bereicheLage);
    if (window.ResizeObserver) new ResizeObserver(bereicheLage).observe(img);

    function transkription_panel_toggle(weg) {
        transkription?.classList.toggle('d-none', weg);
    }

    function wenden() {
        const pk = postkarte();
        if (!pk || !pk.rueckseite) return;
        seiteZeigen(seite === 'V' ? 'R' : 'V');
    }

    // Thumbnail-Streifen aufbauen
    items.forEach((el, idx) => {
        const info = JSON.parse(el.dataset.info || '{}');
        const thumb = info.thumb || el.dataset.full;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'archiv-lb-thumb flex-shrink-0 p-0 border-0 bg-transparent';
        btn.dataset.idx = idx;
        btn.innerHTML = `<img src="${thumb}" alt="" loading="lazy"
            style="width:54px;height:54px;object-fit:cover;display:block;border-radius:3px;opacity:.5;transition:opacity .15s,outline .1s">`;
        btn.addEventListener('click', () => show(idx));
        thumbstrip.appendChild(btn);
    });

    function getModal() {
        if (!modal) modal = new bootstrap.Modal(document.getElementById('archiv-lightbox'));
        return modal;
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    function pfadAusUrl(url) {
        try { return new URL(url).searchParams.get('pfad') || ''; }
        catch { return url.includes('pfad=') ? decodeURIComponent(url.split('pfad=')[1].split('&')[0]) : ''; }
    }

    function personUrl(xref) {
        return (cfg.individualUrlTemplate || '').replace('_XREF_', xref);
    }

    function show(idx) {
        current = (idx + items.length) % items.length;
        const d = items[current].dataset;
        const info = JSON.parse(d.info || '{}');

        zoomZuruecksetzen();
        img.src = d.full;
        img.alt = d.title;
        caption.textContent = d.title;
        // In der Lightbox hängt eine Bildschirmfassung; "Vollbild in neuem Tab"
        // soll die Originaldatei zeigen, sonst käme man an die volle Auflösung
        // gar nicht mehr heran.
        if (fullsize) fullsize.href = d.original || d.full;
        // Jede Karte liegt zuerst mit der Vorderseite oben.
        seiteZeigen('V');

        // + Zu Sammlung Button: nur für importierte Fotos
        const sammlungBtn = document.getElementById('archiv-lb-sammlung-btn');
        if (sammlungBtn) {
            const mId = info.media ? true : false;
            sammlungBtn.classList.toggle('d-none', !mId);

            const inSammlungen = info.in_sammlungen || [];
            document.querySelectorAll('.archiv-sammlung-toggle').forEach(btn => {
                const cid = parseInt(btn.dataset.cid);
                const drin = inSammlungen.includes(cid);
                btn.querySelector('.archiv-sammlung-check').textContent = drin ? '✓' : '○';
                btn.dataset.drin = drin ? '1' : '0';
            });
        }

        const parts = [];
        if (info.datum) parts.push('📅 ' + info.datum);
        // Bevorzugt die in webtrees verknüpften Personen; nur wenn es keine
        // gibt, die im Dateikopf hinterlegten Namen (info.personen).
        // Nur die ersten Namen: die Kopfzeile darf nicht schrumpfen, eine
        // ungekürzte Liste (z. B. ein Wappen an 300 Personen) würde umbrechen
        // und den Bildbereich darunter auf Höhe 0 quetschen.
        const wtNamen = (info.wt_personen || []).map(p => p.name);
        const personen = wtNamen.length ? wtNamen : (info.personen || []);
        if (personen.length) {
            const gesamt = wtNamen.length
                ? (info.personen_gesamt || wtNamen.length)
                : personen.length;
            const rest = gesamt - Math.min(3, personen.length);
            parts.push('👤 ' + personen.slice(0, 3).join(', ') + (rest > 0 ? ' +' + rest : ''));
        }
        meta.textContent = parts.join('  ·  ');

        link.classList.toggle('d-none', !info.media);
        if (info.media) link.href = info.media;

        // Thumbnail-Streifen: aktiven markieren + einblenden
        thumbstrip.querySelectorAll('.archiv-lb-thumb img').forEach((t, i) => {
            const aktiv = i === current;
            t.style.opacity = aktiv ? '1' : '.45';
            t.style.outline = aktiv ? '2px solid #fff' : 'none';
        });
        const aktivThumb = thumbstrip.querySelectorAll('.archiv-lb-thumb')[current];
        if (aktivThumb) aktivThumb.scrollIntoView({ inline: 'nearest', block: 'nearest' });

        if (sidebar && !sidebar.classList.contains('d-none')) {
            fillSidebar(d, info);
        }
    }

    function fillSidebar(d, info) {
        const exifBeschr = info.exif_beschreibung || '';
        document.getElementById('archiv-edit-beschreibung').value = exifBeschr;
        document.getElementById('archiv-edit-datum').value = info.datum_iso || '';

        // Postkarte: statt der einen Beschreibung drei Felder, dazu "Datum
        // unsicher". Die Felder kommen aus den Abschnitten, die der Server
        // aus der Beschreibung gelesen hat.
        const pk = info.postkarte || null;
        const pkFelder = document.getElementById('archiv-edit-postkarte');
        const beschrFeld = document.getElementById('archiv-edit-beschreibung-feld');
        const unsicherFeld = document.getElementById('archiv-edit-datum-unsicher-feld');
        const unsicher = document.getElementById('archiv-edit-datum-unsicher');
        if (pkFelder && beschrFeld) {
            pkFelder.classList.toggle('d-none', !pk);
            beschrFeld.classList.toggle('d-none', !!pk);
            document.getElementById('archiv-edit-beide')?.classList.toggle('d-none', !(pk && pk.rueckseite));
            if (pk) {
                document.getElementById('archiv-edit-motiv').value = pk.motiv || '';
                document.getElementById('archiv-edit-transkription').value = pk.transkription || '';
                document.getElementById('archiv-edit-notiz').value = pk.notiz || '';
            }
        }
        if (unsicherFeld && unsicher) {
            unsicherFeld.classList.toggle('d-none', !pk);
            unsicher.checked = !!info.datum_unsicher;
        }
        // Umbenennen einer Seite wuerde das Paar trennen - bei Karten nicht anbieten.
        document.getElementById('archiv-datei-rename-btn')?.classList.toggle('d-none', !!(pk && pk.rueckseite));
        document.getElementById('archiv-edit-personen').value = (info.personen || []).join(', ');
        document.getElementById('archiv-edit-keywords').value = (info.keywords || []).join(', ');
        if (status) status.textContent = '';

        // Dateiinfo
        const dateiSec = document.getElementById('archiv-datei-section');
        const dateiInfo = document.getElementById('archiv-datei-info');
        if (info.breite && dateiSec) {
            const kb = info.groesse_kb >= 1024
                ? (info.groesse_kb / 1024).toFixed(1) + ' MB'
                : info.groesse_kb + ' KB';
            dateiInfo.innerHTML =
                `📐 ${info.breite} × ${info.hoehe} px<br>💾 ${kb} · ${info.format || ''}`;
            dateiSec.classList.remove('d-none');
        } else if (dateiSec) {
            dateiSec.classList.add('d-none');
        }

        // Dateiname anzeigen + Rename-Vorbereitung
        const dateiNameText = document.getElementById('archiv-datei-name-text');
        const dateiNameDiv = document.getElementById('archiv-datei-name');
        const renameForm = document.getElementById('archiv-datei-rename-form');
        const aktuellerPfad = pfadAusUrl(d.full);
        if (dateiNameText && aktuellerPfad) {
            const dateiname = aktuellerPfad.split('/').pop();
            dateiNameText.textContent = dateiname;
            dateiNameText.title = aktuellerPfad;
            if (renameForm) renameForm.classList.add('d-none');
            if (dateiNameDiv) dateiNameDiv.classList.remove('d-none');
        }

        // Abgleich EXIF ↔ webtrees
        const abgleichSec = document.getElementById('archiv-abgleich-section');
        const abgleichList = document.getElementById('archiv-abgleich-list');
        if (abgleichSec && info.wt_titel !== undefined) {
            const diffs = [];
            const wtTitel = info.wt_titel || '';
            if (exifBeschr !== wtTitel && (exifBeschr || wtTitel)) {
                diffs.push({
                    feld: T.beschreibungTitel,
                    exif: exifBeschr || T.leer,
                    wt: wtTitel || T.leer,
                    btn: wtTitel ? wtTitel : null,
                    ziel: 'archiv-edit-beschreibung',
                });
            }
            const wtListe = (info.wt_personen || []).map(p => p.name);
            // Bei sehr vielen Verknüpfungen liegt nur ein Ausschnitt vor.
            // Dann keine Übernahme anbieten – sie würde die vollständige Liste
            // im Dateikopf durch den Ausschnitt ersetzen.
            const wtGekuerzt = (info.personen_gesamt || wtListe.length) > wtListe.length;
            const exifP = (info.personen || []).slice().sort().join(', ');
            const wtP = wtListe.slice().sort().join(', ');
            if (exifP !== wtP && (exifP || wtP)) {
                diffs.push({
                    feld: T.personen,
                    exif: exifP || T.keine,
                    wt: wtGekuerzt
                        ? wtP + ' ' + platzhalter(T.insgesamt, info.personen_gesamt)
                        : (wtP || T.keine),
                    btn: (wtP && !wtGekuerzt) ? wtP : null,
                    ziel: 'archiv-edit-personen',
                });
            }

            if (diffs.length) {
                abgleichList.innerHTML = diffs.map((d, i) => `
                    <div class="mb-3 pb-2 border-bottom border-secondary">
                        <div class="text-warning fw-semibold mb-1">${escapeHtml(d.feld)}</div>
                        <div class="text-white-50" style="font-size:.7rem">
                            <span class="badge bg-secondary me-1">EXIF</span> ${escapeHtml(d.exif)}<br>
                            <span class="badge bg-info me-1">webtrees</span> ${escapeHtml(d.wt)}
                        </div>
                        ${d.btn ? `<button type="button" class="btn btn-sm btn-outline-warning mt-1 abgleich-take"
                                  data-idx="${i}" style="font-size:.7rem">${escapeHtml(T.inExifUebernehmen)}</button>` : ''}
                    </div>
                `).join('');
                abgleichList.querySelectorAll('.abgleich-take').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const d = diffs[parseInt(btn.dataset.idx)];
                        const el = document.getElementById(d.ziel);
                        if (el && d.btn) {
                            el.value = d.btn;
                            el.style.background = '#3a3';
                            setTimeout(() => el.style.background = '', 600);
                        }
                    });
                });
                abgleichSec.classList.remove('d-none');
            } else {
                abgleichSec.classList.add('d-none');
            }
        }

        const wtSection = document.getElementById('archiv-wt-section');
        const wtPersonen = document.getElementById('archiv-wt-personen');
        const wtNotiz = document.getElementById('archiv-wt-notiz');
        const wtLink = document.getElementById('archiv-wt-link');

        const wtP = info.wt_personen || [];
        const hat = wtP.length || info.wt_notiz || info.wt_edit;

        if (hat) {
            wtSection.classList.remove('d-none');
            // wtP ist serverseitig gedeckelt (MAX_PERSONEN_JE_BILD). Den Rest
            // nicht ausgeben, sondern auf die webtrees-Medienseite verweisen –
            // dort stehen ohnehin alle Verknüpfungen.
            const gesamtP = info.personen_gesamt || wtP.length;
            let html = wtP.map(p =>
                `<a href="${escapeHtml(personUrl(p.xref))}" class="d-flex align-items-center gap-1 text-decoration-none mb-1"
                    style="color:#90cdf4;font-size:.85rem">
                    👤 ${escapeHtml(p.name)}
                 </a>`
            ).join('');
            if (gesamtP > wtP.length) {
                const weitere = gesamtP - wtP.length;
                html += info.wt_edit
                    ? `<a href="${escapeHtml(info.wt_edit)}" class="d-block text-decoration-none mb-1"
                          style="color:#90cdf4;font-size:.8rem">${escapeHtml(platzhalter(T.undWeitere, weitere))}</a>`
                    : `<div class="text-white-50 mb-1" style="font-size:.8rem">${escapeHtml(platzhalter(T.undWeitere, weitere))}</div>`;
            }
            wtPersonen.innerHTML = html;
            wtNotiz.textContent = info.wt_notiz || '';
            if (info.wt_edit) {
                wtLink.href = info.wt_edit;
                wtLink.classList.remove('d-none');
            } else {
                wtLink.classList.add('d-none');
            }
        } else {
            wtSection.classList.add('d-none');
        }
    }

    // Galerie-Klick
    items.forEach((el, idx) => {
        el.addEventListener('click', e => {
            e.preventDefault();
            show(idx);
            getModal().show();
        });
    });

    document.getElementById('archiv-lb-prev').addEventListener('click', () => show(current - 1));
    document.getElementById('archiv-lb-next').addEventListener('click', () => show(current + 1));

    // ---------------------------------------------------------------
    // Berühren: Zoomen, Schieben, Wischen.
    //
    // Auf dem Telefon ist das Modul vor allem zum Herzeigen da, und dort
    // begrenzt bei Querformat-Fotos die Breite: 384 Pixel breit heißt bei 3:2
    // gerade 256 Pixel hoch, egal wie viel Platz darunter frei ist. Ohne
    // Vergrößern erkennt man kein Gesicht.
    //
    // Reihenfolge der Gesten: zwei Finger vergrößern, ein Finger schiebt das
    // vergrößerte Bild, und nur bei unvergrößertem Bild blättert ein Wischen
    // weiter. Sonst würde jedes Verschieben zum nächsten Foto springen.
    // ---------------------------------------------------------------
    let zoomZuruecksetzen = () => {};
    // Drehen nur zum Lesen: um 90 Grad, je Bildseite gemerkt, solange die
    // Seite offen ist. Gespeichert wird nichts - die Datei bleibt, wie sie ist.
    let drehen = () => {};
    let drehungLaden = () => {};

    (function () {
        const flaeche = img && img.parentElement;
        if (!flaeche) return;

        const MAX = 5;
        let skala = 1, vx = 0, vy = 0;
        let drehung = 0;                      // 0, 90, 180, 270
        const drehungJeBild = new Map();      // Bildadresse -> Drehung
        let startAbstand = 0, startSkala = 1;
        let startX = 0, startY = 0, startVx = 0, startVy = 0, startZeit = 0;
        let modus = null;
        let letzterTipp = 0, letzterTippX = 0, letzterTippY = 0;
        let tippUhr = null;

        const lightbox = document.getElementById('archiv-lightbox');

        // Einmal tippen nimmt Kopfzeile und Vorschauleiste weg. Der Zug muss
        // warten, bis ein zweiter Tipp ausgeschlossen ist - sonst blinkte die
        // Leiste bei jedem Doppeltipp kurz auf.
        //
        // Unsere eigenen Leisten sind dabei nur die Hälfte: Adressleiste oben
        // und Systemleiste unten gehören dem Browser und gehen allein über die
        // Fullscreen-API weg. Die verlangt eine echte Geste - die 330 ms
        // Wartezeit liegen weit innerhalb des Zeitfensters, das der Browser
        // dafür offen hält. Wo sie fehlt (iPhone) oder abgeschaltet ist,
        // bleibt es beim Wegräumen unserer eigenen Leisten.
        function vollbild(an) {
            try {
                if (an && !document.fullscreenElement) {
                    const el = document.documentElement;
                    const anfordern = el.requestFullscreen || el.webkitRequestFullscreen;
                    if (anfordern) {
                        const p = anfordern.call(el);
                        if (p && p.catch) p.catch(() => {});
                    }
                } else if (!an && document.fullscreenElement && document.exitFullscreen) {
                    const p = document.exitFullscreen();
                    if (p && p.catch) p.catch(() => {});
                }
            } catch (e) { /* Vollbild ist Zugabe, kein Muss */ }
        }

        function kahlUmschalten() {
            const kahl = lightbox.classList.toggle('archiv-kahl');
            // Nur hinein, nie wieder heraus: jedes Betreten des Vollbilds blendet
            // der Browser mit seinem Sicherheitshinweis ein ("… ist jetzt im
            // Vollbildmodus"). Der ist nicht abschaltbar, also soll er einmal je
            // Lightbox kommen und nicht bei jedem zweiten Tippen. Verlassen wird
            // das Vollbild erst beim Schließen - oder vom Nutzer selbst.
            if (kahl) vollbild(true);
        }

        // Wer das Vollbild mit der Systemgeste verlässt, soll auch die Leisten
        // zurückbekommen - sonst steht die Anzeige halb umgeschaltet da.
        document.addEventListener('fullscreenchange', () => {
            if (!document.fullscreenElement) lightbox.classList.remove('archiv-kahl');
        });

        // touch-action gehoert auf die Flaeche, nicht nur aufs Bild: die
        // Handler haengen an der Flaeche, und neben dem Bild ist schwarzer
        // Rand. Ohne das rollt der Browser dort die Seite, statt uns die
        // Geste zu geben.
        flaeche.style.touchAction = 'none';
        img.style.touchAction = 'none';
        img.style.transformOrigin = 'center center';
        img.style.willChange = 'transform';

        const abstand = (a, b) => Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);

        const quer = () => drehung === 90 || drehung === 270;

        // Hochkant gedreht passt das Bild nicht mehr in seine Box: so weit
        // verkleinern (oder vergroessern), dass es in die Flaeche passt.
        function einpassen() {
            if (!quer() || !img.offsetWidth || !img.offsetHeight) return 1;
            return Math.min(flaeche.clientWidth / img.offsetHeight, flaeche.clientHeight / img.offsetWidth);
        }

        function grenzenEinhalten() {
            // Das vergrößerte Bild darf nicht aus dem Rahmen geschoben werden.
            const k = einpassen() * skala;
            const breite = quer() ? img.offsetHeight : img.offsetWidth;
            const hoehe  = quer() ? img.offsetWidth  : img.offsetHeight;
            const maxX = Math.max(0, (breite * k - flaeche.clientWidth)  / 2);
            const maxY = Math.max(0, (hoehe  * k - flaeche.clientHeight) / 2);
            vx = Math.min(maxX, Math.max(-maxX, vx));
            vy = Math.min(maxY, Math.max(-maxY, vy));
        }

        function anwenden(weich) {
            grenzenEinhalten();
            img.style.transition = weich ? 'transform .18s ease-out' : '';
            img.style.transform  = drehung === 0
                ? `translate(${vx}px, ${vy}px) scale(${skala})`
                : `translate(${vx}px, ${vy}px) rotate(${drehung}deg) scale(${einpassen() * skala})`;
            bereicheLage();
        }

        zoomZuruecksetzen = function () {
            skala = 1; vx = 0; vy = 0;
            img.style.transition = '';
            img.style.transform = '';
            if (drehung !== 0) anwenden(false);
            bereicheLage();
        };

        drehen = function (schritt) {
            drehung = (drehung + schritt + 360) % 360;
            skala = 1; vx = 0; vy = 0;
            drehungJeBild.set(img.src, drehung);
            anwenden(true);
            const btn = document.getElementById('archiv-lb-drehen');
            btn?.setAttribute('aria-pressed', drehung !== 0 ? 'true' : 'false');
        };

        // Nach dem Wechsel des Bildes: die Lage, in der es zuletzt lag.
        drehungLaden = function () {
            drehung = drehungJeBild.get(img.src) || 0;
            skala = 1; vx = 0; vy = 0;
            anwenden(false);
            document.getElementById('archiv-lb-drehen')
                ?.setAttribute('aria-pressed', drehung !== 0 ? 'true' : 'false');
        };

        // Die Groesse fuers Einpassen kennt erst das geladene Bild; und im
        // Vollbild oder ohne Leisten aendert sich die Flaeche.
        img.addEventListener('load', () => { if (drehung !== 0) anwenden(false); });
        if (window.ResizeObserver) {
            new ResizeObserver(() => { if (drehung !== 0) anwenden(false); }).observe(flaeche);
        }

        function umschalten(punktX, punktY) {
            if (skala > 1) {
                skala = 1; vx = 0; vy = 0;
            } else {
                skala = 2.5;
                // Auf den angetippten Punkt zufahren, nicht auf die Mitte.
                const r = flaeche.getBoundingClientRect();
                vx = (r.left + r.width  / 2 - punktX) * (skala - 1);
                vy = (r.top  + r.height / 2 - punktY) * (skala - 1);
            }
            anwenden(true);
        }

        flaeche.addEventListener('touchstart', e => {
            if (e.touches.length === 2) {
                modus = 'zoomen';
                startAbstand = abstand(e.touches[0], e.touches[1]);
                startSkala = skala;
            } else if (e.touches.length === 1) {
                const t = e.touches[0];
                modus = skala > 1 ? 'schieben' : 'wischen';
                startX = t.clientX; startY = t.clientY;
                startVx = vx; startVy = vy;
                startZeit = Date.now();
            }
        }, { passive: false });

        flaeche.addEventListener('touchmove', e => {
            if (modus === 'zoomen' && e.touches.length === 2) {
                e.preventDefault();
                const jetzt = abstand(e.touches[0], e.touches[1]);
                if (startAbstand > 0) {
                    skala = Math.min(MAX, Math.max(1, startSkala * (jetzt / startAbstand)));
                    anwenden(false);
                }
            } else if (modus === 'schieben' && e.touches.length === 1) {
                e.preventDefault();
                const t = e.touches[0];
                vx = startVx + (t.clientX - startX);
                vy = startVy + (t.clientY - startY);
                anwenden(false);
            }
        }, { passive: false });

        flaeche.addEventListener('touchend', e => {
            if (modus === 'zoomen') {
                // Fast unvergrößert wieder einrasten, sonst bleibt ein Rest.
                if (skala < 1.05) { skala = 1; vx = 0; vy = 0; anwenden(true); }
                modus = null;
                return;
            }

            const t = e.changedTouches[0];
            const dx = t.clientX - startX;
            const dy = t.clientY - startY;
            const dauer = Date.now() - startZeit;

            // Doppeltippen: zweimal kurz an fast derselben Stelle.
            if (Math.abs(dx) < 12 && Math.abs(dy) < 12 && dauer < 300) {
                const jetzt = Date.now();
                if (jetzt - letzterTipp < 320 &&
                    Math.abs(t.clientX - letzterTippX) < 40 &&
                    Math.abs(t.clientY - letzterTippY) < 40) {
                    clearTimeout(tippUhr);
                    umschalten(t.clientX, t.clientY);
                    letzterTipp = 0;
                    modus = null;
                    return;
                }
                letzterTipp = jetzt;
                letzterTippX = t.clientX;
                letzterTippY = t.clientY;
                clearTimeout(tippUhr);
                tippUhr = setTimeout(kahlUmschalten, 330);
            }

            // Blättern nur bei unvergrößertem Bild, sonst schiebt man ja.
            if (modus === 'wischen' && skala === 1) {
                if (Math.abs(dx) >= 45 && Math.abs(dx) >= Math.abs(dy) * 1.5 && dauer <= 800) {
                    show(dx < 0 ? current + 1 : current - 1);
                }
            }
            modus = null;
        }, { passive: false });

        // Mit der Maus: Doppelklick vergrößert, Rad zoomt bei gedrückter Strg-Taste.
        flaeche.addEventListener('dblclick', e => umschalten(e.clientX, e.clientY));
        flaeche.addEventListener('wheel', e => {
            if (!e.ctrlKey) return;
            e.preventDefault();
            skala = Math.min(MAX, Math.max(1, skala * (e.deltaY < 0 ? 1.15 : 1 / 1.15)));
            if (skala === 1) { vx = 0; vy = 0; }
            anwenden(false);
        }, { passive: false });

        // Jede Lightbox faengt mit Leisten und ohne Zoom an: wer sie beim
        // letzten Bild weggetippt hat, sucht sie sonst beim naechsten Oeffnen.
        lightbox.addEventListener('hidden.bs.modal', () => {
            clearTimeout(tippUhr);
            lightbox.classList.remove('archiv-kahl');
            vollbild(false);
            zoomZuruecksetzen();
        });
    })();

    document.getElementById('archiv-lightbox').addEventListener('keydown', e => {
        // In der Seitenleiste wird getippt - dort gehoeren die Tasten dem Feld.
        if (e.target && e.target.matches && e.target.matches('input, textarea, select')) return;
        if (e.key === 'ArrowLeft') show(current - 1);
        if (e.key === 'ArrowRight') show(current + 1);
        // W wie wenden, F wie flip.
        if (e.key === 'w' || e.key === 'W') wenden();
        // F wie Vollbild - wie in den meisten Bildbetrachtern.
        if (e.key === 'f' || e.key === 'F') vollUmschalten();
        // R wie rotieren: rechtsherum, mit Umschalttaste zurueck.
        // Strg/Cmd+R bleibt Neuladen.
        if (!e.ctrlKey && !e.metaKey && !e.altKey) {
            if (e.key === 'r') drehen(90);
            if (e.key === 'R') drehen(-90);
        }
    });
    wendenBtn?.addEventListener('click', wenden);
    document.getElementById('archiv-lb-drehen')?.addEventListener('click', e => drehen(e.shiftKey ? -90 : 90));

    // Bildschirmfuellend: der Dialog nimmt das ganze Fenster, und der
    // Browser geht ins Vollbild, wo er darf. Verlaesst der Nutzer das
    // Vollbild mit Esc, bleibt der Dialog gross - Esc schliesst ihn danach
    // wie gewohnt.
    const vollBtn = document.getElementById('archiv-lb-voll');
    const lightboxEl = document.getElementById('archiv-lightbox');
    function vollUmschalten() {
        const an = lightboxEl.classList.toggle('archiv-voll');
        vollBtn?.setAttribute('aria-pressed', an ? 'true' : 'false');
        try {
            if (an && !document.fullscreenElement && document.documentElement.requestFullscreen) {
                const p = document.documentElement.requestFullscreen();
                if (p && p.catch) p.catch(() => {});
            } else if (!an && document.fullscreenElement && document.exitFullscreen) {
                const p = document.exitFullscreen();
                if (p && p.catch) p.catch(() => {});
            }
        } catch (e) { /* Vollbild ist Zugabe */ }
    }
    vollBtn?.addEventListener('click', vollUmschalten);
    lightboxEl.addEventListener('hidden.bs.modal', () => {
        lightboxEl.classList.remove('archiv-voll');
        vollBtn?.setAttribute('aria-pressed', 'false');
    });

    // + Zu Sammlung Toggle
    document.querySelectorAll('.archiv-sammlung-toggle').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.preventDefault();
            const cid = btn.dataset.cid;
            const drin = btn.dataset.drin === '1';
            const aktion = drin ? 'entfernen' : 'hinzufuegen';
            const d = items[current].dataset;
            const info = JSON.parse(d.info || '{}');
            const mId = info.media ? new URL(info.media).searchParams.get('xref') : null;
            // Die Zuordnung haengt am Pfad der Datei; ohne ihn lehnt der Server ab.
            const pfad = pfadAusUrl(d.full);
            if (!mId || !pfad) return;

            const body = new FormData();
            body.append('_csrf', csrf);
            body.append('collection_id', cid);
            body.append('pfad', pfad);
            body.append('m_id', mId);
            body.append('aktion', aktion);

            try {
                const res = await fetch(toggleRoute, { method: 'POST', body });
                const json = await res.json();
                if (json.ok) {
                    const neuDrin = json.istDrin;
                    btn.querySelector('.archiv-sammlung-check').textContent = neuDrin ? '✓' : '○';
                    btn.dataset.drin = neuDrin ? '1' : '0';
                    const infoObj = JSON.parse(d.info || '{}');
                    const cidNum = parseInt(cid);
                    if (neuDrin) {
                        infoObj.in_sammlungen = [...(infoObj.in_sammlungen || []), cidNum];
                    } else {
                        infoObj.in_sammlungen = (infoObj.in_sammlungen || []).filter(c => c !== cidNum);
                    }
                    items[current].dataset.info = JSON.stringify(infoObj);
                }
            } catch { /* Netzwerkfehler ignorieren */ }
        });
    });

    // Seitenleiste öffnen
    editBtn?.addEventListener('click', () => {
        const d = items[current].dataset;
        const info = JSON.parse(d.info || '{}');
        fillSidebar(d, info);
        sidebar.classList.remove('d-none');
    });

    document.getElementById('archiv-edit-cancel')?.addEventListener('click', () => {
        sidebar.classList.add('d-none');
    });

    // Datei umbenennen
    document.getElementById('archiv-datei-rename-btn')?.addEventListener('click', () => {
        const nameDiv = document.getElementById('archiv-datei-name');
        const form = document.getElementById('archiv-datei-rename-form');
        const input = document.getElementById('archiv-datei-rename-input');
        const aktName = document.getElementById('archiv-datei-name-text').textContent;
        input.value = aktName;
        nameDiv.classList.add('d-none');
        form.classList.remove('d-none');
        input.focus();
        input.select();
    });

    document.getElementById('archiv-datei-rename-cancel')?.addEventListener('click', () => {
        document.getElementById('archiv-datei-rename-form').classList.add('d-none');
        document.getElementById('archiv-datei-name').classList.remove('d-none');
    });

    document.getElementById('archiv-datei-rename-save')?.addEventListener('click', async () => {
        const input = document.getElementById('archiv-datei-rename-input');
        const statusEl = document.getElementById('archiv-datei-rename-status');
        const csrfEl = document.getElementById('archiv-edit-csrf');
        const csrfTok = csrfEl ? csrfEl.value : csrf;
        const altPfad = pfadAusUrl(items[current].dataset.full);
        const neuName = input.value.trim();
        if (!neuName || !altPfad) return;

        statusEl.textContent = '⏳ ' + T.umbenennen;
        statusEl.style.color = 'white';

        const body = new FormData();
        body.append('_csrf', csrfTok);
        body.append('pfad', altPfad);
        body.append('neuer_name', neuName);

        try {
            const res = await fetch(renameRoute, { method: 'POST', body });
            const json = await res.json();
            if (json.ok) {
                statusEl.textContent = '✓ ' + T.umbenannt;
                statusEl.style.color = '#90ee90';
                const neuPfad = json.neu_pfad;
                const baseUrl = items[current].dataset.full.split('pfad=')[0];
                const neuFull = baseUrl + 'pfad=' + encodeURIComponent(neuPfad);
                items[current].dataset.full = neuFull;
                document.getElementById('archiv-datei-name-text').textContent = json.neu_name;
                img.src = neuFull;
                setTimeout(() => {
                    document.getElementById('archiv-datei-rename-form').classList.add('d-none');
                    document.getElementById('archiv-datei-name').classList.remove('d-none');
                    statusEl.textContent = '';
                }, 1500);
            } else {
                statusEl.textContent = '✗ ' + (json.fehler || T.fehler);
                statusEl.style.color = '#ff6b6b';
            }
        } catch (err) {
            statusEl.textContent = '✗ ' + T.netzwerkfehler;
            statusEl.style.color = '#ff6b6b';
        }
    });

    // EXIF speichern
    document.getElementById('archiv-edit-save')?.addEventListener('click', async () => {
        const route = document.getElementById('archiv-edit-route').value;
        const csrfEl = document.getElementById('archiv-edit-csrf');
        const csrfTok = csrfEl ? csrfEl.value : csrf;
        const pfad = pfadAusUrl(items[current].dataset.full);

        const pk = postkarte();
        let beschreibung = document.getElementById('archiv-edit-beschreibung').value;
        let motiv = '', transkription = '', notiz = '';
        if (pk) {
            // Dieselbe Form wie Postkarten::beschreibung() auf dem Server:
            // feste Ueberschriften, leere Abschnitte fallen weg, ein Motiv
            // allein steht ohne Ueberschrift.
            motiv = document.getElementById('archiv-edit-motiv').value.trim();
            transkription = document.getElementById('archiv-edit-transkription').value.trim();
            notiz = document.getElementById('archiv-edit-notiz').value.trim();
            if (!transkription && !notiz) {
                beschreibung = motiv;
            } else {
                const teile = [];
                if (motiv) teile.push('Motiv: ' + motiv);
                if (transkription) teile.push('Transkription:\n' + transkription);
                if (notiz) teile.push('Notiz: ' + notiz);
                beschreibung = teile.join('\n');
            }
        }

        const body = new FormData();
        body.append('_csrf', csrfTok);
        body.append('pfad', pfad);
        body.append('beschreibung', beschreibung);
        body.append('datum', document.getElementById('archiv-edit-datum').value);
        body.append('personen', document.getElementById('archiv-edit-personen').value);
        body.append('keywords', document.getElementById('archiv-edit-keywords').value);
        if (pk) {
            if (pk.rueckseite) body.append('partner', pk.rueckseite.pfad);
            body.append('datum_unsicher', document.getElementById('archiv-edit-datum-unsicher')?.checked ? '1' : '0');
        }

        status.textContent = '⏳ ' + T.speichern;
        status.style.color = 'white';

        try {
            const res = await fetch(route, { method: 'POST', body });
            const json = await res.json();
            if (json.ok) {
                status.textContent = '✓ ' + T.gespeichert;
                status.style.color = '#90ee90';
                const neu = pk ? motiv : beschreibung;
                if (pk) {
                    // Die Kachel und die Lightbox kennen die Karte nur ueber
                    // data-info - nachziehen, sonst zeigt das naechste Wenden
                    // die alte Transkription.
                    const infoObj = JSON.parse(items[current].dataset.info || '{}');
                    infoObj.exif_beschreibung = beschreibung;
                    infoObj.datum_iso = document.getElementById('archiv-edit-datum').value;
                    infoObj.datum_unsicher = !!document.getElementById('archiv-edit-datum-unsicher')?.checked;
                    infoObj.postkarte = Object.assign({}, infoObj.postkarte, { motiv, transkription, notiz });
                    items[current].dataset.info = JSON.stringify(infoObj);
                    if (transkriptionText && seite === 'R') {
                        transkriptionText.textContent = transkription;
                        transkription_panel_toggle(transkription === '');
                    }
                    const titel = items[current].querySelector('.archiv-pk-titel');
                    if (titel && neu) titel.textContent = neu;
                }
                if (neu) {
                    caption.textContent = neu + (pk && seite === 'R' ? '  ·  ' + T.rueckseite : '');
                    items[current].dataset.title = neu;
                    const card = items[current].closest('.col')?.querySelector('.card-body div');
                    if (card) card.textContent = neu;
                }
            } else {
                status.textContent = '✗ ' + (json.fehler || T.fehler);
                status.style.color = '#ff6b6b';
            }
        } catch {
            status.textContent = '✗ ' + T.netzwerkfehler;
            status.style.color = '#ff6b6b';
        }
    });
});
