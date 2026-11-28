/**
 * Pages de la refonte (VHB 3.4.0) :
 * 1. photos des emplacements choisies dans VHB > Photos (window.VHB_PHOTOS) ;
 * 2. légendes « [Photo : …] » de la maquette masquées ;
 * 3. squelettes de chargement : une zone « vhb-sk-z » reste en squelette jusqu'à ce que
 *    son composant lui ajoute la classe « vhb-pret » (au plus 10 secondes).
 */
( function () {
	var D = window.VHB_PHOTOS || { page: '', photos: {} };
	var P = D.photos || {};
	var reduit = window.matchMedia ? window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches : false;

	function taille( el, p ) {
		var w = el.getBoundingClientRect().width * ( window.devicePixelRatio || 1 );
		if ( w > 1536 ) { return p.u; }
		return w > 1024 ? p.m : p.l;
	}
	function couche( el, p ) {
		var c = document.createElement( 'div' );
		c.className = 'vhb-ph-c';
		c.style.backgroundImage = 'url("' + String( taille( el, p ) ).replace( /"/g, '%22' ) + '")';
		c.style.backgroundPosition = p.x + '% ' + p.y + '%';
		if ( p.a ) { c.setAttribute( 'role', 'img' ); c.setAttribute( 'aria-label', p.a ); }
		return c;
	}
	function poser( el, liste, modale ) {
		if ( ! el || ! liste || ! liste.length || el.classList.contains( 'vhb-ph-ok' ) ) { return; }
		if ( window.getComputedStyle( el ).position === 'static' ) { el.style.position = 'relative'; }
		el.classList.add( 'vhb-ph-ok' );
		var cs = liste.map( function ( p ) { var c = couche( el, p ); el.appendChild( c ); return c; } );
		cs[ 0 ].classList.add( 'on' );
		if ( modale ) {
			modale.setAttribute( 'data-modale', liste[ 0 ].u );
			if ( liste[ 0 ].a ) { modale.setAttribute( 'data-modale-titre', liste[ 0 ].a ); }
		}
		if ( cs.length > 1 ) {
			if ( reduit ) { return; }
			var k = 0;
			setInterval( function () {
				cs[ k ].classList.remove( 'on' );
				k = ( k + 1 ) % cs.length;
				cs[ k ].classList.add( 'on' );
			}, 6000 );
		}
	}
	// vignette vidéo (VHB > Photos) : aperçu muet dans la vignette, lecture en grand dans la modale de la page
	var LECTURE = '<svg width="22" height="22" viewBox="0 0 24 24" fill="#FFFFFF"><path d="M8 5.5v13l11-6.5z"></path></svg>';
	function videoPoser( el, p, phw ) {
		if ( ! el || el.classList.contains( 'vhb-ph-ok' ) ) { return; }
		if ( window.getComputedStyle( el ).position === 'static' ) { el.style.position = 'relative'; }
		el.classList.add( 'vhb-ph-ok' );
		var v = el.querySelector( 'video' );
		if ( ! v ) {
			v = document.createElement( 'video' );
			v.className = 'vidv';
			v.muted = true;
			v.setAttribute( 'muted', '' );
			v.setAttribute( 'playsinline', '' );
			v.setAttribute( 'aria-hidden', 'true' );
			v.style.cssText = 'position: absolute; left: 0; top: 0; width: 100%; height: 100%; object-fit: cover; background: #0E1015;';
			el.insertBefore( v, el.firstChild );
		}
		if ( p.p ) {
			// image mise en avant de la vidéo : affichée telle quelle (sans préchargement, sinon l'image de la vidéo la remplace)
			v.poster = p.p;
			v.preload = 'none';
			v.src = p.v;
		} else {
			v.removeAttribute( 'poster' );
			v.preload = 'metadata';
			v.src = p.v + '#t=1'; // aperçu : l'image de la vidéo à 1 seconde
		}
		v.style.objectPosition = p.x + '% ' + p.y + '%';
		if ( ! el.querySelector( '.vp' ) ) {
			var b = document.createElement( 'span' );
			b.className = 'vp';
			b.style.cssText = 'position: relative; z-index: 1; width: 64px; height: 64px; border-radius: 50%; background: #0E1015; display: flex; align-items: center; justify-content: center;';
			b.innerHTML = LECTURE;
			el.appendChild( b );
		}
		if ( phw ) {
			phw.setAttribute( 'data-modale-type', 'video' );
			phw.setAttribute( 'data-modale', p.v );
			if ( p.a ) { phw.setAttribute( 'data-modale-titre', p.a ); }
			phw.setAttribute( 'aria-label', 'Voir la vidéo en grand' );
		}
	}
	// une photo remplace la vidéo de la maquette : la vignette redevient une photo
	function sansVideo( el, phw ) {
		Array.prototype.forEach.call( el.querySelectorAll( 'video, .vp' ), function ( x ) { x.parentNode.removeChild( x ); } );
		if ( phw ) {
			phw.setAttribute( 'data-modale-type', 'image' );
			phw.setAttribute( 'aria-label', 'Agrandir la photo' );
		}
	}
	function vignette( el, liste ) {
		if ( ! liste || ! liste.length ) { return; }
		if ( liste[ 0 ].t === 'v' ) { videoPoser( el, liste[ 0 ], el.parentNode ); return; }
		if ( el.querySelector( 'video' ) ) { sansVideo( el, el.parentNode ); }
		poser( el, liste, el.parentNode );
	}
	function tous( sel ) { return Array.prototype.slice.call( document.querySelectorAll( sel ) ); }

	// 1. Photos
	if ( D.page === 'pratiquer' ) {
		tous( '.vhb2-hero .vhb2-kbz' ).forEach( function ( el ) { poser( el, P.hero ); } );
		tous( '.vhb2-sec .vhb2-kbz' ).forEach( function ( el, i ) { poser( el, P[ 'sec' + ( i + 1 ) ] ); } );
	} else if ( D.page !== 'accueil' ) {
		tous( '.vhb3-d .kb, .vhb3-m .kb' ).forEach( function ( el ) {
			if ( P.hero && P.hero.length ) { poser( el, P.hero ); return; }
			// en-tête sans photo : les rayures de la maquette restent fixes (zoomées, elles scintillent)
			el.classList.add( 'vhb-ph-fixe' );
		} );
		[ '.vhb3-d', '.vhb3-m' ].forEach( function ( v ) {
			tous( v + ' .phw > .ph' ).forEach( function ( el, i ) { vignette( el, P[ 'photo' + ( i + 1 ) ] ); } );
		} );
	}

	// 2. Légendes de la maquette
	tous( '.vhb3-d *, .vhb3-m *, .vhb2 *, .vhb2-hero *, .vhb2-sec *' ).forEach( function ( el ) {
		if ( el.children.length ) { return; }
		var t = ( el.textContent || '' ).trim();
		if ( t.indexOf( '[Photo' ) !== 0 ) { return; }
		if ( el.classList.contains( 'ph' ) ) { el.classList.add( 'vhb-ph-muet' ); } else { el.style.visibility = 'hidden'; }
	} );

	// 3. Squelettes : filet de sécurité si une donnée n'arrive jamais
	setTimeout( function () {
		tous( '.vhb-sk-z' ).forEach( function ( el ) { el.classList.add( 'vhb-pret' ); } );
	}, 10000 );
} )();
