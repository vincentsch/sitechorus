<?php
/**
 * The comparison benchmark's site, as data: one plugin-neutral definition
 * of a fictional kitchen and garden blog in English (the main language) and
 * German, which every lab writes with WordPress's own functions and every
 * multilingual plugin translates its own way.
 *
 * @package SiteChorus\Tools
 */

/**
 * The content of the benchmark site, in English and German:
 *
 * - 100 posts per language: 25 topics, each with four notes (the first
 *   notes, what went wrong, the tools, one year later), with a manual
 *   excerpt, a heading, paragraphs and a list, in 8 categories with 20
 *   tags; six topics have a featured image (six images in all);
 * - 10 pages per language, with a static front page and a posts page;
 * - a primary menu with 8 items (pages, a child page and two categories);
 * - the footer widgets of Twenty Twenty-One (search, recent posts,
 *   categories, archives);
 * - the site title and tagline.
 *
 * English texts avoid apostrophes, quotes, dashes and ellipses, which
 * WordPress rewrites into typographic characters when it shows them, so a
 * text on a page is the text written here. The texts reuse the fictional
 * kitchen and garden of the lab's bilingual site.
 */
final class SiteChorusBenchContent {

	/**
	 * The site title and tagline.
	 */
	public const SITE = array(
		'title'   => array(
			'en' => 'Kitchen and Garden Notes',
			'de' => 'Küchen- und Gartennotizen',
		),
		'tagline' => array(
			'en' => 'Notes from a fictional kitchen and garden',
			'de' => 'Notizen aus einer erfundenen Küche und einem Garten',
		),
	);

	/**
	 * Categories: key => English name and slug, German name and slug.
	 */
	public const CATEGORIES = array(
		'baking'        => array( 'Baking', 'baking', 'Backen', 'backen' ),
		'garden'        => array( 'Garden', 'garden', 'Garten', 'garten' ),
		'compost'       => array( 'Compost', 'compost', 'Kompost', 'kompost' ),
		'preserving'    => array( 'Preserving', 'preserving', 'Einmachen', 'einmachen' ),
		'allotment'     => array( 'Allotment', 'allotment', 'Schrebergarten', 'schrebergarten' ),
		'kitchen-tools' => array( 'Kitchen tools', 'kitchen-tools', 'Küchengeräte', 'kuechengeraete' ),
		'travel-notes'  => array( 'Travel notes', 'travel-notes', 'Reisenotizen', 'reisenotizen' ),
		'seasons'       => array( 'Seasons', 'seasons', 'Jahreszeiten', 'jahreszeiten' ),
	);

	/**
	 * Tags: key => English name and slug, German name and slug.
	 */
	public const TAGS = array(
		'bread'      => array( 'bread', 'bread', 'Brot', 'brot' ),
		'starter'    => array( 'starter', 'starter', 'Sauerteig', 'sauerteig' ),
		'cake'       => array( 'cake', 'cake', 'Kuchen', 'kuchen' ),
		'plums'      => array( 'plums', 'plums', 'Pflaumen', 'pflaumen' ),
		'garlic'     => array( 'garlic', 'garlic', 'Knoblauch', 'knoblauch' ),
		'autumn'     => array( 'autumn', 'autumn', 'Herbst', 'herbst' ),
		'tomatoes'   => array( 'tomatoes', 'tomatoes', 'Tomaten', 'tomaten' ),
		'seeds'      => array( 'seeds', 'seeds', 'Saatgut', 'saatgut' ),
		'composting' => array( 'composting', 'composting', 'Kompostieren', 'kompostieren' ),
		'beds'       => array( 'beds', 'beds', 'Beete', 'beete' ),
		'mulching'   => array( 'mulching', 'mulching', 'Mulchen', 'mulchen' ),
		'apples'     => array( 'apples', 'apples', 'Äpfel', 'aepfel' ),
		'oats'       => array( 'oats', 'oats', 'Hafer', 'hafer' ),
		'herbs'      => array( 'herbs', 'herbs', 'Kräuter', 'kraeuter' ),
		'rhubarb'    => array( 'rhubarb', 'rhubarb', 'Rhabarber', 'rhabarber' ),
		'spring'     => array( 'spring', 'spring', 'Frühling', 'fruehling' ),
		'rosemary'   => array( 'rosemary', 'rosemary', 'Rosmarin', 'rosmarin' ),
		'leaves'     => array( 'leaves', 'leaves', 'Laub', 'laub' ),
		'water'      => array( 'water', 'water', 'Wasser', 'wasser' ),
		'knives'     => array( 'knives', 'knives', 'Messer', 'messer' ),
	);

	/**
	 * Featured images: key => file name, English title and alternative
	 * text, German alternative text, colour.
	 */
	public const IMAGES = array(
		'rye-loaf'         => array( 'rye-loaf', 'Rye loaf', 'A dark rye loaf on a wooden board', 'Ein dunkles Roggenbrot auf einem Holzbrett', array( 120, 80, 50 ) ),
		'plum-cake'        => array( 'plum-cake', 'Plum cake', 'A tray of plum cake with cinnamon sugar', 'Ein Blech Pflaumenkuchen mit Zimtzucker', array( 110, 50, 90 ) ),
		'tomato-seedlings' => array( 'tomato-seedlings', 'Tomato seedlings', 'Tomato seedlings on a windowsill', 'Tomatensämlinge auf der Fensterbank', array( 200, 60, 40 ) ),
		'compost-heap'     => array( 'compost-heap', 'Compost heap', 'A compost heap under a tarpaulin', 'Ein Komposthaufen unter einer Plane', array( 90, 70, 40 ) ),
		'herb-spiral'      => array( 'herb-spiral', 'Herb spiral', 'A herb spiral built from old bricks', 'Eine Kräuterspirale aus alten Ziegeln', array( 80, 140, 70 ) ),
		'ellenholm-shore'  => array( 'ellenholm-shore', 'Ellenholm shore', 'The north shore of Ellenholm at low tide', 'Das Nordufer von Ellenholm bei Ebbe', array( 70, 110, 160 ) ),
	);

	/**
	 * Topics: key => English title and slug, German title and slug, the
	 * topic as English and German words for a sentence, categories, tags,
	 * an English and German summary and a featured image (or '').
	 */
	public const TOPICS = array(
		'rye-bread'          => array( 'Rye bread with a slow starter', 'rye-bread', 'Roggenbrot mit langsamem Sauerteig', 'roggenbrot', 'rye bread with a slow starter', 'Roggenbrot mit langsamem Sauerteig', array( 'baking' ), array( 'bread', 'starter' ), 'Feed the starter the evening before. In the morning it should smell sour and sweet at once.', 'Den Sauerteig am Abend vorher füttern. Am Morgen sollte er zugleich sauer und süß riechen.', 'rye-loaf' ),
		'plum-cake'          => array( 'Plum cake for a rainy Sunday', 'plum-cake', 'Pflaumenkuchen für einen verregneten Sonntag', 'pflaumenkuchen', 'plum cake', 'Pflaumenkuchen', array( 'baking', 'seasons' ), array( 'cake', 'plums' ), 'Halve the plums and set them close together on the dough. A little cinnamon sugar on top is all it needs.', 'Die Pflaumen halbieren und dicht an dicht auf den Teig setzen. Etwas Zimtzucker obendrauf genügt.', 'plum-cake' ),
		'planting-garlic'    => array( 'Planting garlic in October', 'planting-garlic', 'Knoblauch im Oktober pflanzen', 'knoblauch-pflanzen', 'garlic planted in October', 'Knoblauch im Oktober', array( 'garden', 'seasons' ), array( 'garlic', 'autumn' ), 'Separate the cloves and push them into loose soil, pointed end up. Cover them with straw and wait for spring.', 'Die Zehen trennen und mit der Spitze nach oben in lockere Erde stecken. Mit Stroh abdecken und auf den Frühling warten.', '' ),
		'tomatoes'           => array( 'Tomatoes from seed', 'tomatoes', 'Tomaten aus Samen', 'tomaten-aus-samen', 'tomatoes grown from seed', 'Tomaten aus Samen', array( 'garden' ), array( 'tomatoes', 'seeds' ), 'Sow the seeds on a warm windowsill in March and move the seedlings outside after the last frost.', 'Die Samen im März auf einer warmen Fensterbank aussäen und die Sämlinge nach dem letzten Frost ins Freie setzen.', 'tomato-seedlings' ),
		'bokashi-bucket'     => array( 'Starting a bokashi bucket', 'bokashi-bucket', 'Einen Bokashi-Eimer ansetzen', 'bokashi-eimer', 'a bokashi bucket in the kitchen', 'Bokashi-Eimer in der Küche', array( 'compost' ), array( 'composting' ), 'Kitchen scraps go in layers, each one pressed down and sprinkled with bran. The lid stays closed between meals.', 'Küchenabfälle kommen in Schichten hinein, jede festgedrückt und mit Kleie bestreut. Zwischen den Mahlzeiten bleibt der Deckel zu.', '' ),
		'compost-in-winter'  => array( 'Compost in winter', 'compost-in-winter', 'Kompost im Winter', 'kompost-im-winter', 'a compost heap in winter', 'Komposthaufen im Winter', array( 'compost', 'seasons' ), array( 'composting', 'leaves' ), 'A heap that is covered with a tarpaulin keeps working through the cold months, only more slowly.', 'Ein mit einer Plane abgedeckter Haufen arbeitet auch in den kalten Monaten weiter, nur langsamer.', 'compost-heap' ),
		'sourdough-crackers' => array( 'Sourdough crackers', 'sourdough-crackers', 'Sauerteig-Cracker', 'sauerteig-cracker', 'crackers from leftover starter', 'Cracker aus übrigem Sauerteig', array( 'baking' ), array( 'starter' ), 'Leftover starter, flour and a little oil make a dough that bakes into thin, crisp crackers.', 'Übriger Sauerteig, Mehl und etwas Öl ergeben einen Teig, der zu dünnen, knusprigen Crackern gebacken wird.', '' ),
		'mulching-beds'      => array( 'Mulching the beds', 'mulching-beds', 'Die Beete mulchen', 'beete-mulchen', 'mulching the beds', 'Mulchen der Beete', array( 'garden' ), array( 'beds', 'mulching' ), 'A layer of grass cuttings keeps the soil moist and the weeds down through the summer.', 'Eine Schicht Rasenschnitt hält den Boden feucht und das Unkraut den ganzen Sommer über klein.', '' ),
		'apple-crumble'      => array( 'Apple crumble with oats', 'apple-crumble', 'Apfelcrumble mit Haferflocken', 'apfelcrumble', 'apple crumble with oats', 'Apfelcrumble mit Haferflocken', array( 'baking' ), array( 'apples', 'oats' ), 'Sour apples, a handful of oats and cold butter rubbed into flour are all this crumble needs.', 'Säuerliche Äpfel, eine Handvoll Haferflocken und kalte Butter, mit Mehl verrieben, mehr braucht dieser Crumble nicht.', '' ),
		'seed-swap'          => array( 'Notes from the seed swap', 'seed-swap', 'Notizen vom Saatguttausch', 'saatguttausch', 'the seed swap at the allotment', 'Saatguttausch im Schrebergarten', array( 'allotment' ), array( 'seeds' ), 'Forty people brought paper bags of seeds, and most of them went home with more than they brought.', 'Vierzig Leute brachten Papiertüten voller Samen mit, und die meisten gingen mit mehr nach Hause, als sie mitgebracht hatten.', '' ),
		'herb-spiral'        => array( 'Building a herb spiral', 'herb-spiral', 'Eine Kräuterspirale bauen', 'kraeuterspirale', 'a herb spiral of old bricks', 'Kräuterspirale aus alten Ziegeln', array( 'garden' ), array( 'herbs' ), 'Old bricks, a barrow of gravel and some sand make a spiral with a dry top and a damp foot.', 'Alte Ziegel, eine Schubkarre Kies und etwas Sand ergeben eine Spirale mit trockener Spitze und feuchtem Fuß.', 'herb-spiral' ),
		'oat-biscuits'       => array( 'Oat biscuits for the shed', 'oat-biscuits', 'Haferkekse für den Schuppen', 'haferkekse', 'oat biscuits for long days outside', 'Haferkekse für lange Tage draußen', array( 'baking' ), array( 'oats' ), 'A tin of oat biscuits on the shelf in the shed has saved more than one long afternoon.', 'Eine Dose Haferkekse im Regal des Schuppens hat schon so manchen langen Nachmittag gerettet.', '' ),
		'rhubarb-forcing'    => array( 'Forcing rhubarb under a bucket', 'rhubarb-forcing', 'Rhabarber unter einem Eimer treiben', 'rhabarber-treiben', 'rhubarb forced under a bucket', 'Rhabarber unter einem Eimer', array( 'garden', 'seasons' ), array( 'rhubarb', 'spring' ), 'An upturned bucket over the crown in February gives pale, tender stalks a few weeks early.', 'Ein umgedrehter Eimer über der Pflanze im Februar bringt blasse, zarte Stangen einige Wochen früher.', '' ),
		'focaccia'           => array( 'Focaccia with rosemary', 'focaccia', 'Focaccia mit Rosmarin', 'focaccia-mit-rosmarin', 'focaccia with rosemary', 'Focaccia mit Rosmarin', array( 'baking' ), array( 'bread', 'rosemary' ), 'A wet dough, plenty of olive oil and rosemary from the garden make a bread that is gone by evening.', 'Ein feuchter Teig, reichlich Olivenöl und Rosmarin aus dem Garten ergeben ein Brot, das am Abend verschwunden ist.', '' ),
		'leaf-mould'         => array( 'Making leaf mould', 'leaf-mould', 'Laubkompost ansetzen', 'laubkompost', 'leaf mould from autumn leaves', 'Laubkompost aus Herbstlaub', array( 'compost', 'seasons' ), array( 'leaves', 'autumn', 'composting' ), 'Wet leaves packed into sacks with a few holes turn into dark, crumbly mould in two years.', 'Nasses Laub, in Säcke mit ein paar Löchern gestopft, wird in zwei Jahren zu dunkler, krümeliger Erde.', '' ),
		'scones'             => array( 'Scones on a Saturday', 'scones', 'Scones am Samstag', 'scones-am-samstag', 'scones for a Saturday', 'Scones für den Samstag', array( 'baking' ), array( 'cake' ), 'The dough is mixed with a light hand and cut into rounds that rise tall in a hot oven.', 'Der Teig wird mit leichter Hand gemischt und in Kreise gestochen, die im heißen Ofen hoch aufgehen.', '' ),
		'green-manure'       => array( 'Sowing green manure', 'green-manure', 'Gründüngung säen', 'gruenduengung', 'green manure on empty beds', 'Gründüngung auf leeren Beeten', array( 'allotment' ), array( 'beds', 'seeds' ), 'Clover sown on empty beds in late summer feeds the soil and keeps it covered through the winter.', 'Klee, im Spätsommer auf leere Beete gesät, nährt den Boden und hält ihn über den Winter bedeckt.', '' ),
		'cinnamon-buns'      => array( 'Cinnamon buns', 'cinnamon-buns', 'Zimtschnecken', 'zimtschnecken', 'cinnamon buns', 'Zimtschnecken', array( 'baking' ), array( 'cake' ), 'A soft dough rolled around butter, sugar and cinnamon fills the kitchen with the best smell of the week.', 'Ein weicher Teig, um Butter, Zucker und Zimt gerollt, erfüllt die Küche mit dem besten Duft der Woche.', '' ),
		'water-butt'         => array( 'Fitting a water butt', 'water-butt', 'Eine Regentonne anschließen', 'regentonne', 'a water butt at the shed', 'Regentonne am Schuppen', array( 'allotment' ), array( 'water' ), 'A diverter on the downpipe of the shed fills the butt after every shower.', 'Ein Abzweig am Fallrohr des Schuppens füllt die Tonne nach jedem Schauer.', '' ),
		'flatbread'          => array( 'Flatbread in a pan', 'flatbread', 'Fladenbrot aus der Pfanne', 'fladenbrot', 'flatbread from the pan', 'Fladenbrot aus der Pfanne', array( 'baking' ), array( 'bread' ), 'Flour, water, salt and a hot dry pan are enough for bread in twenty minutes.', 'Mehl, Wasser, Salz und eine heiße trockene Pfanne genügen für Brot in zwanzig Minuten.', '' ),
		'pruning-currants'   => array( 'Pruning currants', 'pruning-currants', 'Johannisbeeren schneiden', 'johannisbeeren-schneiden', 'pruning currant bushes', 'Schnitt der Johannisbeeren', array( 'garden' ), array( 'autumn' ), 'The oldest stems come out at the base, so that young wood can carry the fruit of next summer.', 'Die ältesten Triebe werden am Boden entfernt, damit junges Holz die Früchte des nächsten Sommers tragen kann.', '' ),
		'pickled-beans'      => array( 'Pickled green beans', 'pickled-beans', 'Eingelegte grüne Bohnen', 'eingelegte-bohnen', 'pickled green beans', 'Eingelegte grüne Bohnen', array( 'preserving' ), array( 'herbs' ), 'Blanch the beans, pack them into jars with dill and pour the hot brine over them.', 'Die Bohnen blanchieren, mit Dill in Gläser schichten und den heißen Sud darübergießen.', '' ),
		'plum-jam'           => array( 'Plum jam without pectin', 'plum-jam', 'Pflaumenmarmelade ohne Geliermittel', 'pflaumenmarmelade', 'plum jam without pectin', 'Pflaumenmarmelade ohne Geliermittel', array( 'preserving', 'seasons' ), array( 'plums' ), 'Ripe plums cooked slowly with sugar set on their own, if you have the patience to wait.', 'Reife Pflaumen, langsam mit Zucker gekocht, werden von selbst fest, wenn man die Geduld zum Warten hat.', '' ),
		'sharpening-knives'  => array( 'Sharpening kitchen knives', 'sharpening-knives', 'Küchenmesser schärfen', 'kuechenmesser-schaerfen', 'sharpening kitchen knives', 'Schärfen von Küchenmessern', array( 'kitchen-tools' ), array( 'knives' ), 'A whetstone, a little water and a steady angle bring a dull knife back in ten minutes.', 'Ein Wetzstein, etwas Wasser und ein gleichmäßiger Winkel machen ein stumpfes Messer in zehn Minuten wieder scharf.', '' ),
		'island-walk'        => array( 'Three quiet days on Ellenholm', 'island-walk', 'Drei ruhige Tage auf Ellenholm', 'ellenholm', 'the island of Ellenholm', 'Insel Ellenholm', array( 'travel-notes' ), array( 'water' ), 'The ferry leaves twice a day, and nobody seems to mind. We walked the north shore and counted forty-one sheep.', 'Die Fähre fährt zweimal am Tag, und niemanden scheint das zu stören. Wir sind am Nordufer entlanggelaufen und haben einundvierzig Schafe gezählt.', 'ellenholm-shore' ),
	);

	/**
	 * The four notes of each topic: title and slug patterns (`%1$s` the
	 * topic title or slug), the excerpt, heading, paragraphs and list
	 * (`%1$s` the topic as words for a sentence), English then German.
	 */
	public const NOTES = array(
		'first'    => array(
			'en' => array(
				'title'      => '%1$s',
				'slug'       => '%1$s',
				'excerpt'    => 'Our first notes on %1$s: how it went, what we would keep and what we would change.',
				'heading'    => 'How it went',
				'paragraphs' => array(
					'These are our first notes on %1$s. We wrote them down on the evening after each attempt, while the details were still fresh.',
					'The first attempt took most of a Saturday. The second one took half as long, because we knew where everything was.',
					'Most of the work is waiting. We used the time to tidy the shed, to read and to drink a lot of tea.',
					'Next time we will try %1$s again in another month and compare the two results side by side.',
				),
				'list'       => array( 'Start early in the day', 'Write down every step', 'Keep the notebook dry', 'Ask the neighbours for advice' ),
				'closing'    => 'If you try %1$s yourself, start small. A small first attempt teaches as much as a large one.',
			),
			'de' => array(
				'title'      => '%1$s',
				'slug'       => '%1$s',
				'excerpt'    => 'Unsere ersten Notizen zum Thema %1$s: wie es lief, was wir beibehalten und was wir ändern würden.',
				'heading'    => 'Wie es lief',
				'paragraphs' => array(
					'Das sind unsere ersten Notizen zum Thema %1$s. Wir haben sie am Abend nach jedem Versuch aufgeschrieben, solange die Einzelheiten noch frisch waren.',
					'Der erste Versuch hat fast einen ganzen Samstag gedauert. Der zweite ging doppelt so schnell, weil wir wussten, wo alles lag.',
					'Die meiste Arbeit ist Warten. Wir haben die Zeit genutzt, um den Schuppen aufzuräumen, zu lesen und viel Tee zu trinken.',
					'Beim nächsten Mal probieren wir es in einem anderen Monat noch einmal und vergleichen beide Ergebnisse. Das Thema bleibt: %1$s.',
				),
				'list'       => array( 'Früh am Tag anfangen', 'Jeden Schritt aufschreiben', 'Das Notizbuch trocken halten', 'Die Nachbarn um Rat fragen' ),
				'closing'    => 'Wer es selbst versuchen will, sollte klein anfangen. Ein kleiner erster Versuch lehrt so viel wie ein großer, auch beim Thema %1$s.',
			),
		),
		'mistakes' => array(
			'en' => array(
				'title'      => '%1$s: what went wrong',
				'slug'       => '%1$s-what-went-wrong',
				'excerpt'    => 'Not everything worked with %1$s. These are the mistakes we made and how we noticed them.',
				'heading'    => 'What went wrong',
				'paragraphs' => array(
					'Not every attempt at %1$s went well. This note collects the mistakes, so that we do not make them twice.',
					'The worst mistake was impatience. We checked too often, moved things that should have stayed and started again too soon.',
					'The second mistake was the weather. A cold week can undo a good plan, and there is nothing to do but wait.',
					'Looking back, every mistake with %1$s taught us something that the books had left out.',
				),
				'list'       => array( 'Too little patience', 'Too much water', 'The wrong week', 'No notes at all' ),
				'closing'    => 'We still make mistakes with %1$s, but now we make new ones.',
			),
			'de' => array(
				'title'      => '%1$s: was schiefging',
				'slug'       => '%1$s-was-schiefging',
				'excerpt'    => 'Thema %1$s: Nicht alles hat geklappt. Das sind unsere Fehler und wie wir sie bemerkt haben.',
				'heading'    => 'Was schiefging',
				'paragraphs' => array(
					'Thema %1$s: Nicht jeder Versuch ist gelungen. Diese Notiz sammelt die Fehler, damit wir sie nicht zweimal machen.',
					'Der schlimmste Fehler war Ungeduld. Wir haben zu oft nachgesehen, Dinge bewegt, die hätten liegen bleiben sollen, und zu früh neu angefangen.',
					'Der zweite Fehler war das Wetter. Eine kalte Woche kann einen guten Plan zunichtemachen, und es bleibt nur das Warten.',
					'Im Rückblick hat uns jeder Fehler beim Thema %1$s etwas gelehrt, das in den Büchern fehlte.',
				),
				'list'       => array( 'Zu wenig Geduld', 'Zu viel Wasser', 'Die falsche Woche', 'Gar keine Notizen' ),
				'closing'    => 'Wir machen beim Thema %1$s immer noch Fehler, aber jetzt sind es neue.',
			),
		),
		'tools'    => array(
			'en' => array(
				'title'      => '%1$s: the tools we used',
				'slug'       => '%1$s-tools',
				'excerpt'    => 'The tools we used for %1$s, from the ones we could not do without to the ones we never touched.',
				'heading'    => 'The tools',
				'paragraphs' => array(
					'This note lists the tools we used for %1$s. Most of them were already in the shed or the kitchen drawer.',
					'A good tool does one thing well and lasts for years. We bought nothing new for this, and we did not miss anything.',
					'The most useful tool was a simple notebook. It remembers the dates, the weather and the small changes from one attempt to the next.',
					'For %1$s, a few tools turned out to be unnecessary. We list them anyway, so that nobody buys them for this.',
				),
				'list'       => array( 'A notebook and a pencil', 'A kitchen scale', 'A sharp knife', 'A bucket with a lid' ),
				'closing'    => 'Borrow before you buy. Most tools for %1$s are in a neighbouring shed already.',
			),
			'de' => array(
				'title'      => '%1$s: unser Werkzeug',
				'slug'       => '%1$s-werkzeug',
				'excerpt'    => 'Das Werkzeug zum Thema %1$s, von dem, worauf wir nicht verzichten konnten, bis zu dem, was wir nie angefasst haben.',
				'heading'    => 'Das Werkzeug',
				'paragraphs' => array(
					'Diese Notiz zählt das Werkzeug auf, das wir zum Thema %1$s gebraucht haben. Das meiste lag schon im Schuppen oder in der Küchenschublade.',
					'Ein gutes Werkzeug kann eine Sache gut und hält jahrelang. Wir haben dafür nichts Neues gekauft und nichts vermisst.',
					'Das nützlichste Werkzeug war ein einfaches Notizbuch. Es merkt sich die Daten, das Wetter und die kleinen Änderungen von einem Versuch zum nächsten.',
					'Zum Thema %1$s hat sich manches Werkzeug als unnötig erwiesen. Wir zählen es trotzdem auf, damit niemand es dafür kauft.',
				),
				'list'       => array( 'Ein Notizbuch und ein Bleistift', 'Eine Küchenwaage', 'Ein scharfes Messer', 'Ein Eimer mit Deckel' ),
				'closing'    => 'Erst leihen, dann kaufen. Das meiste Werkzeug zum Thema %1$s steht schon im Schuppen nebenan.',
			),
		),
		'year'     => array(
			'en' => array(
				'title'      => '%1$s: one year later',
				'slug'       => '%1$s-one-year-later',
				'excerpt'    => 'A year after our first notes on %1$s, we look at what lasted and what we do differently now.',
				'heading'    => 'One year later',
				'paragraphs' => array(
					'A year has passed since our first notes on %1$s. This note looks at what lasted and what did not.',
					'Some habits stayed with us all year. Others we dropped after a few weeks, and nobody missed them.',
					'The biggest change was the timing. We now start a few weeks earlier and finish before the evenings get dark.',
					'We will keep writing about %1$s, once a season, as long as there is something new to say.',
				),
				'list'       => array( 'Start a few weeks earlier', 'Keep fewer things', 'Share the results', 'Write a note every season' ),
				'closing'    => 'One year of %1$s fits on four pages of the notebook. The next year will need more.',
			),
			'de' => array(
				'title'      => '%1$s: ein Jahr später',
				'slug'       => '%1$s-ein-jahr-spaeter',
				'excerpt'    => 'Ein Jahr nach unseren ersten Notizen zum Thema %1$s sehen wir uns an, was geblieben ist und was wir heute anders machen.',
				'heading'    => 'Ein Jahr später',
				'paragraphs' => array(
					'Seit unseren ersten Notizen zum Thema %1$s ist ein Jahr vergangen. Diese Notiz zeigt, was geblieben ist und was nicht.',
					'Manche Gewohnheiten sind uns das ganze Jahr geblieben. Andere haben wir nach ein paar Wochen aufgegeben, und niemand hat sie vermisst.',
					'Die größte Änderung war der Zeitpunkt. Wir fangen jetzt ein paar Wochen früher an und sind fertig, bevor die Abende dunkel werden.',
					'Wir schreiben weiter zum Thema %1$s, einmal pro Jahreszeit, solange es etwas Neues zu sagen gibt.',
				),
				'list'       => array( 'Ein paar Wochen früher anfangen', 'Weniger Dinge behalten', 'Die Ergebnisse teilen', 'In jeder Jahreszeit eine Notiz schreiben' ),
				'closing'    => 'Ein Jahr zum Thema %1$s passt auf vier Seiten des Notizbuchs. Das nächste Jahr wird mehr brauchen.',
			),
		),
	);

	/**
	 * Pages: key => English title and slug, German title and slug, parent
	 * page key, English and German text.
	 */
	public const PAGES = array(
		'home'          => array( 'Home', 'home', 'Startseite', 'startseite', '', 'Welcome to a fictional journal about baking, gardening and the odd trip, written for testing.', 'Willkommen in einem erfundenen Tagebuch über Backen, Gärtnern und die eine oder andere Reise, geschrieben zum Testen.' ),
		'journal'       => array( 'Journal', 'journal', 'Tagebuch', 'tagebuch', '', '', '' ),
		'about'         => array( 'About this journal', 'about', 'Über dieses Tagebuch', 'ueber-uns', '', 'Who writes here and why. Three people share one allotment, one kitchen and one notebook.', 'Wer hier schreibt und warum. Drei Leute teilen sich einen Schrebergarten, eine Küche und ein Notizbuch.' ),
		'team'          => array( 'The garden team', 'team', 'Das Gartenteam', 'gartenteam', 'about', 'Three people and a wheelbarrow, every Saturday from April to October.', 'Drei Leute und eine Schubkarre, jeden Samstag von April bis Oktober.' ),
		'contact'       => array( 'Contact', 'contact', 'Kontakt', 'kontakt', '', 'Write to the address in the footer. Nobody will answer, because this site is made up.', 'Schreib an die Adresse in der Fußzeile. Niemand wird antworten, denn diese Seite ist erfunden.' ),
		'seasons'       => array( 'Seasons in the garden', 'seasons-in-the-garden', 'Jahreszeiten im Garten', 'jahreszeiten-im-garten', '', 'What grows when, month by month, in a small garden in the north.', 'Was wann wächst, Monat für Monat, in einem kleinen Garten im Norden.' ),
		'garden-club'   => array( 'The garden club', 'garden-club', 'Der Gartenverein', 'gartenverein', '', 'Tuesdays at the allotment, rain or shine. Bring a cup and a pair of gloves.', 'Dienstags im Schrebergarten, bei jedem Wetter. Bring eine Tasse und ein Paar Handschuhe mit.' ),
		'recipes'       => array( 'Recipe index', 'recipes', 'Rezeptverzeichnis', 'rezepte', '', 'All recipes of the journal, sorted by season and by how long they take.', 'Alle Rezepte des Tagebuchs, sortiert nach Jahreszeit und danach, wie lange sie dauern.' ),
		'allotment-map' => array( 'Map of the allotment', 'allotment-map', 'Plan des Schrebergartens', 'plan-des-schrebergartens', '', 'Twelve beds, a shed, a water butt and a bench in the shade.', 'Zwölf Beete, ein Schuppen, eine Regentonne und eine Bank im Schatten.' ),
		'privacy-note'  => array( 'Privacy note', 'privacy-note', 'Hinweis zum Datenschutz', 'datenschutz', '', 'This site keeps no data about its readers. It is a test site with made-up content.', 'Diese Seite speichert keine Daten über ihre Leser. Sie ist eine Testseite mit erfundenen Inhalten.' ),
	);

	/**
	 * The page shown as the front page and the posts page.
	 */
	public const FRONT_PAGE = 'home';
	public const POSTS_PAGE = 'journal';

	/**
	 * The primary menu, in order: kind (`page` or `category`), key, parent
	 * item (the key of an earlier page item, or '').
	 */
	public const MENU = array(
		array( 'page', 'home', '' ),
		array( 'page', 'journal', '' ),
		array( 'category', 'garden', '' ),
		array( 'category', 'baking', '' ),
		array( 'page', 'about', '' ),
		array( 'page', 'team', 'about' ),
		array( 'page', 'garden-club', '' ),
		array( 'page', 'contact', '' ),
	);

	/**
	 * The menu's name in each language.
	 */
	public const MENU_NAME = array(
		'en' => 'Primary',
		'de' => 'Hauptmenü',
	);

	/**
	 * The pages the benchmark measures: the front page, one article (the
	 * first notes on rye bread, with a featured image and two tags) and one
	 * category archive (Garden, with several pages of posts).
	 */
	public const MEASURED_POST     = 'rye-bread:first';
	public const MEASURED_CATEGORY = 'garden';

	/**
	 * The first post's date; each later post is two days newer.
	 */
	public const FIRST_DATE = '2026-03-01 09:00:00';

	/**
	 * Every post, in the order they are written (oldest first): key
	 * `<topic>:<note>` => fields per language and what they belong to.
	 *
	 * @return array<string,array{topic:string,note:string,date:string,categories:list<string>,tags:list<string>,image:string,en:array<string,mixed>,de:array<string,mixed>}>
	 */
	public static function posts(): array {
		$posts = array();
		$index = 0;

		foreach ( self::NOTES as $note => $languages ) {
			foreach ( self::TOPICS as $topic => $fields ) {
				$date = gmdate( 'Y-m-d H:i:s', (int) strtotime( self::FIRST_DATE . ' +' . ( 2 * $index ) . ' days' ) );
				++$index;

				$posts[ $topic . ':' . $note ] = array(
					'topic'      => $topic,
					'note'       => $note,
					'date'       => $date,
					'categories' => $fields[6],
					'tags'       => $fields[7],
					'image'      => $fields[10],
					'en'         => self::post_fields( $languages['en'], $fields[0], $fields[1], $fields[4], $fields[8] ),
					'de'         => self::post_fields( $languages['de'], $fields[2], $fields[3], $fields[5], $fields[9] ),
				);
			}
		}

		return $posts;
	}

	/**
	 * The fields of one post in one language.
	 *
	 * @param array<string,mixed> $note    The note's patterns in the language.
	 * @param string              $title   The topic's title.
	 * @param string              $slug    The topic's slug.
	 * @param string              $words   The topic as words for a sentence.
	 * @param string              $summary The topic's summary.
	 * @return array{title:string,slug:string,excerpt:string,heading:string,paragraphs:list<string>,list:list<string>}
	 */
	private static function post_fields( array $note, string $title, string $slug, string $words, string $summary ): array {
		$paragraphs   = array_map( static fn ( string $pattern ): string => sprintf( $pattern, $words ), $note['paragraphs'] );
		$paragraphs[] = sprintf( $note['closing'], $words );

		return array(
			'title'      => sprintf( $note['title'], $title ),
			'slug'       => sprintf( $note['slug'], $slug ),
			'excerpt'    => sprintf( $note['excerpt'], $words ),
			'heading'    => $note['heading'],
			'paragraphs' => array_merge( array( $summary ), $paragraphs ),
			'list'       => $note['list'],
		);
	}

	/**
	 * A post's content as blocks: the summary, a heading, paragraphs, a
	 * list and the closing paragraph.
	 *
	 * @param array{heading:string,paragraphs:list<string>,list:list<string>} $fields A post's fields in one language.
	 * @return string
	 */
	public static function post_content( array $fields ): string {
		$paragraphs = $fields['paragraphs'];
		$closing    = array_pop( $paragraphs );
		$first      = array_shift( $paragraphs );
		$content    = self::paragraph( (string) $first ) . self::paragraph( (string) array_shift( $paragraphs ) );
		$content   .= '<!-- wp:heading --><h2 class="wp-block-heading">' . esc_html( $fields['heading'] ) . '</h2><!-- /wp:heading -->';

		foreach ( $paragraphs as $paragraph ) {
			$content .= self::paragraph( $paragraph );
		}

		$items = '';

		foreach ( $fields['list'] as $item ) {
			$items .= '<!-- wp:list-item --><li>' . esc_html( $item ) . '</li><!-- /wp:list-item -->';
		}

		return $content . '<!-- wp:list --><ul class="wp-block-list">' . $items . '</ul><!-- /wp:list -->' . self::paragraph( (string) $closing );
	}

	/**
	 * A page's content in one language: its text as a paragraph, or nothing.
	 *
	 * @param string $text The page's text.
	 * @return string
	 */
	public static function page_content( string $text ): string {
		return '' === $text ? '' : self::paragraph( $text );
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Every English text the site shows, with its German translation: titles,
	 * excerpts, headings, paragraphs, list items, page texts, category and
	 * tag names, image texts, the site title and tagline and the menu name.
	 * A plugin that translates a page's text as it is served fills its
	 * dictionary from this list.
	 *
	 * @return array<string,string>
	 */
	public static function texts(): array {
		$texts = array(
			self::SITE['title']['en']   => self::SITE['title']['de'],
			self::SITE['tagline']['en'] => self::SITE['tagline']['de'],
		);

		foreach ( array_merge( self::CATEGORIES, self::TAGS ) as $term ) {
			$texts[ $term[0] ] = $term[2];
		}

		foreach ( self::IMAGES as $image ) {
			$texts[ $image[2] ] = $image[3];
		}

		foreach ( self::PAGES as $page ) {
			$texts[ $page[0] ] = $page[2];

			if ( '' !== $page[5] ) {
				$texts[ $page[5] ] = $page[6];
			}
		}

		foreach ( self::posts() as $post ) {
			$texts[ $post['en']['title'] ]   = $post['de']['title'];
			$texts[ $post['en']['excerpt'] ] = $post['de']['excerpt'];
			$texts[ $post['en']['heading'] ] = $post['de']['heading'];

			foreach ( $post['en']['paragraphs'] as $index => $paragraph ) {
				$texts[ $paragraph ] = $post['de']['paragraphs'][ $index ];
			}

			foreach ( $post['en']['list'] as $index => $item ) {
				$texts[ $item ] = $post['de']['list'][ $index ];
			}
		}

		return $texts;
	}

	/**
	 * What the site holds per language, for the check after seeding and the
	 * report.
	 *
	 * @return array{posts:int,pages:int,categories:int,tags:int,images:int,featured:int,menu_items:int}
	 */
	public static function size(): array {
		return array(
			'posts'      => count( self::TOPICS ) * count( self::NOTES ),
			'pages'      => count( self::PAGES ),
			'categories' => count( self::CATEGORIES ),
			'tags'       => count( self::TAGS ),
			'images'     => count( self::IMAGES ),
			'featured'   => count( array_filter( self::posts(), static fn ( array $post ): bool => '' !== $post['image'] ) ),
			'menu_items' => count( self::MENU ),
		);
	}

	/**
	 * Titles and names per language, to count what a lab holds.
	 *
	 * @param string $language `en` or `de`.
	 * @return array{post:list<string>,page:list<string>,category:list<string>,post_tag:list<string>}
	 */
	public static function names( string $language ): array {
		$title = 'en' === $language ? 0 : 2;

		return array(
			'post'     => array_values( array_map( static fn ( array $post ): string => $post[ $language ]['title'], self::posts() ) ),
			'page'     => array_values( array_map( static fn ( array $page ): string => $page[ $title ], self::PAGES ) ),
			'category' => array_values( array_map( static fn ( array $term ): string => $term[ $title ], self::CATEGORIES ) ),
			'post_tag' => array_values( array_map( static fn ( array $term ): string => $term[ $title ], self::TAGS ) ),
		);
	}
}
