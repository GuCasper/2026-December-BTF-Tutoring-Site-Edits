import fs from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
// Manually transcribed from supplied photos. T = ten; x = unspecified low card.
// id | North | South | target | printed % | strategy | optional qualification
const rows = `
1|AKQJ9|x|5|72|TOP
2|AKQJ9x|x|6|86|TOP
3|AKQJ9|xx|5|87|TOP
4|AKQ9x|Jx|5|87|TOP
7|AKQ8x|Jxx|5|98|JACK|Cash the jack first to protect against East being void.
8|AKQT|x|4|50|FT
9|AKQT9|x|5|36|TOP|The book says this is fractionally better than an immediate finesse.
10|AKQTx|x|5|31|FT
11|AKQT|xx|4|50|QFT
12|AKQ9|xx|4|24|FN|Success requires West to hold both the jack and ten.
13|AKTx|Qx|4|50|QFT
15|AKQT9x|x|6|54|TOP
16|AKQTxx|x|6|52|TOP
17|AKQT9|xx|5|54|TOP
18|AKQTx|xx|5|52|TOP
20|AKT9x|Qx|5|54|TOP
21|AKTxx|Qx|5|52|TOP
22|AK9xx|QT|4|100|QRT
23|AKxxx|QT|5|42|FT
25|AKQT|xxx|4|61|KQA|If both defenders follow to the king and queen, cash the ace; the book prefers this to a third-round finesse.
27|AKTx|Qxx|4|61|KQA
29|AKxx|QTx|4|55|AQK
30|ATxx|KQx|4|61|KQA
32|Axxx|KQT|4|55|KQA
33|AKQTxxx|x|7|73|TOP
35|AKQ8xx|Tx|5|100|LT|Lead small to the ten to protect against an adverse void.
37|AK9xx|Q8x|5|73|AQ|The base figure assumes normal defense; the book gives a different continuation against defenders who do not falsecard from J10x.
40|AK9x|Qxxx|4|75|QUEEN|Cash the queen first, protecting against West holding J10xxx.
43|AKTxxx|Q9x|6|100|ACE|Cash the ace first in case either defender is void.
44|AK9xxx|Qxx|6|95|QUEEN|Cash the queen first in case East is void.
46|AKTxx|Q9xx|5|100|ACE
47|AK9xx|Qxxx|5|95|QUEEN
48|AKJT|x|4|11|FJ
49|AKJT9|x|5|18|FJ
51|AKJ9|xx|4|24|FNFJ
53|AK9x|Jx|3|74|LJFN
56|AK9|Jxx|3|24|LN|Success requires West to hold the queen and ten.
58|AKJT9x|x|6|27|FJ
59|AKJ987|x|6|19|FJ
60|AKJT9|xx|5|43|FJ|Do not cash the ace first: Qxxx with West is more likely than a singleton queen with East.
63|AK9xx|Jx|5|7|RJ|West must hold Q10x. Leading small to the nine is another recommended option.
64|AJxxx|K9|5|18|KFJ
65|AKJT|xxx|4|51|AFT
66|AKJ9|xxx|4|29|AFJ
67|AKJx|xxx|4|18|AFJ
68|AKTx|Jxx|4|28|AFT|Lead a small card to the ten after the ace; do not lead the jack into a possible Qx with West.
70|AK9x|Jxx|4|9|LN|West must hold Q10 or Q10x.
71|AKxx|JT9|4|50|FJ
73|AKxx|J9x|4|1|ACE|The only hope is a singleton queen.
74|AKxx|Jxx|3|69|ALJ
75|AJ98|Kxx|4|29|KFJ
76|AJ9x|Kxx|4|29|KFJ
77|AJxx|K9x|4|19|KFJ
78|AJxx|Kxx|4|18|KFJ
80|JTxx|AKx|4|20|ARJ
82|Jxxx|AK9|4|9|LN|Hope that East has Q10 or Q10x.
83|AKJT9xx|x|7|37|FJ
84|AKJ987x|x|7|34|FJ
85|AKJTxx|xx|6|48|FJ|Do not cash the ace first; Qxxx with West is more likely than a singleton queen with East.
86|AKJ9xx|xx|5|88|AFJ
87|AKJxxx|xx|5|85|AFJ
90|AK9xxx|Jx|4|100|LJ
92|AJxxxx|K9|6|34|KFJ
94|AK9xx|Jxx|5|30|AK|If East drops the queen under the ace, adjust the continuation rather than blindly cashing the king.
96|AKxxxx|JT9|5|48|FJ|Do not cash the ace first; preserve the finesse against Qxxx with West.
98|AKxxxx|J9x|5|27|AK|Base play assumes defenders can falsecard from Q10; against defenders who cannot, finesse the nine if West drops the queen on the first round.
99|AJ9xxx|Kxx|5|40|KFJ|Against defenders who do not falsecard, the book slightly prefers the ace if East drops the ten under the king.
101|A9xxxx|KJx|5|37|FJ|Do not cash the ace first: East could hold the singleton queen.
103|AKJT|xxxx|4|53|AFJ
104|AK9x|Jxxx|4|30|AK
105|AK8x|Jxxx|4|27|AK
106|AKxx|J98x|4|33|AK
107|AJxx|K9xx|4|37|FJ
109|AKJxxxxx|x|8|53|AK|With nine cards, the book favors the drop over a first-round finesse.
110|AKJxxxx|xx|7|53|AK
111|AK9xxxx|Jx|7|53|AK|Base figure assumes good defense; additional chances may arise against defenders who always cover the jack and never falsecard from Q10.
112|AJxxxxx|K9|7|53|KA
113|AKJTxx|xxx|6|58|AK
114|AK9xxx|Jxx|6|53|AK
115|AK8xxx|Jxx|5|100|COVER|Lead small toward dummy and cover West's card.
117|AKxxxx|J98|6|53|AK
119|A9xxxx|KJx|6|53|KA
121|AKxxx|JT9x|5|58|AK
123|AJxxx|K987|5|58|KA|The order guards against East being void.
124|AJxxx|K9xx|5|53|AK
125|A9xxx|KJxx|5|53|AK
126|Axxxx|KJ98|5|58|AK|The order guards against West being void.
128|Jxxxx|AK8x|5|53|AK
131|AJxxxxx|Kxx|7|89|KING|Play the king first in case East is void.
133|AJxxxx|Kxxx|6|89|KING
136|AJxxx|Kxxxx|5|89|KING
137|AQJ9|x|3|52|LN
138|AQJ98|x|5|1|FQ|West must hold the king-ten doubleton.
141|AQ9x|Jx|3|56|LJFN|Finesse the nine on the next round, regardless of whether the jack wins.
143|AQxx|J9|3|50|LN|Hope East has a singleton ten or king. The book gives additional chances if East mistakenly plays the king from Kx.
147|AQJ987|x|6|2|FQ|West must hold the king-ten doubleton.
148|AQJ9xx|x|6|2|FQ
149|AQJ98|xx|5|19|FQ
153|AQxxx|Jx|4|44|LJ|Hope for a 3–3 break or Kx with East.
155|QJ9xx|Axx|4|59|ALQ
157|AQJx|xxx|4|18|FQ|Hope West holds Kxx.
158|AQTx|Jxx|4|27|LTLQ|Do not lead the jack: West may have a singleton king.
160|AQ9x|Jxx|4|9|LN|Hope West holds K10 or K10x.
164|AQxx|J9x|4|1|ACE|Hope West holds the singleton king.
167|QJ9x|Axx|4|1|ACE|Hope East holds the singleton king.
168|QJxx|Axx|3|69|ALQLJ
171|J9xx|AQx|3|69|LAT|Lead small to the ace unless East plays the ten; then lead to the queen and jack.
172|Jxxx|AQ9|4|9|LN|Hope East holds K10 or K10x.
173|AQJ9xxx|x|7|14|FQ|Hope West holds Kx or K10.
174|AQJ9xx|xx|6|34|FQ
177|AQxxxx|J9|5|76|LJ|Against defenders who play the king from Kx in East, the book gives an alternative involving the nine and jack.
178|AQxxxxx|Jx|5|73|ACE|Works on 3–2 divisions or a singleton king.
180|AQTxx|Jxx|5|37|FQ|Do not lead the jack because West could have a singleton king.
181|AQ976|J8x|5|25|RJF N|If the jack is covered, finesse the nine next.
184|AQ8xx|Jxx|3|98|RJ8|After a covered jack, lead low to the eight unless East has shown the nine or ten.
186a|AQ6xx|J9x|4|85|RJK9|If West covers the jack with the king, win the ace and lead to the nine.
187|AQxxx|Jxxx|5|14|FQ
188|A9xxx|QJx|3|100|LQ
189|Axxxx|QJ9|4|85|LQLJ
192|Jxxxx|AQ9|5|14|FQ
193|AQJx|xxxx|4|34|FQ
194|AQTx|Jxxx|4|37|FT|Do not lead the jack because West could have a singleton king.
196|AQ9x|Jxxx|3|90|FQJN|If the queen loses, cash the jack; if it holds, finesse the nine.
198|AQxx|J98x|4|19|FQ|Hope West has K, Kxxx, K10, or Kx.
200|AQxx|Jxxx|4|14|FQA|Hope West holds Kx.
202|Axxx|QJxx|3|87|ALQ|Fails only when East has a void or a small singleton.
204|QJxx|A9xx|4|14|RQJ|If the queen wins, lead the jack; if covered or beaten, cash the jack.
205|AQJTxxxx|x|8|27|FQ
206|AQ9xxxx|Jx|7|33|FQ
208|AQ9xxx|Jxx|6|33|FQ
209|AQ8xxx|Jxx|6|27|FQ
210|AQ7xxx|J98|6|33|FQ
212|Axxxxx|QJ9|6|27|RQ
213|Axxxxx|QJx|6|20|RQ
215|QJxxxx|Axx|6|20|RQ
216|J98xxx|AQx|6|33|FQ
217|AQJxx|xxxx|5|45|FQ
219|AQ9xx|Jxxx|5|33|FQ
220|AQ8xx|Jxxx|5|27|FQ
222|A9xxx|QJxx|4|100|LQ
223|Axxxx|QJ9x|5|27|RQJ
224|Axxxx|QJxx|5|20|RQ
225|QJ9xx|Axxx|5|27|RQJ
227|J98xx|AQxx|5|33|FQA|If West plays the ten, the continuation needs adjustment.
228|AJ9xxxxx|Qx|8|50|RQ
229|AQJxxxx|xxx|7|50|FQ
231|QJxxxxx|Axx|7|39|RQ
232|AQJxxx|xxxx|6|50|FQ
234|QJxxxx|Axxx|6|39|RQ
235|AQJxx|xxxxx|5|50|FQ
237|Axxxx|QJxxx|5|39|RQ
238|AQJxxx|xxxxx|6|52|ACE|The book slightly favors the drop over finessing the queen.
239|AKT98|x|5|1|AK|Hope the queen-jack are bare together.
240|AKT9|xx|3|76|FTFN
242|AKT9xx|x|5|9|FT|West must hold QJx or QJ.
243|ATxxx|K9|4|61|LN
244|AKT9|xxx|4|24|FT|West must hold both queen and jack.
245|AK9x|Txx|4|9|FN|West must hold QJx or QJ.
247|ATxx|K9x|4|3|KA|Hope the queen-jack are doubleton together. Cashing ace then king is equivalent for this target.
249|AKT9xxx|x|6|14|FT|West must hold QJ or QJx.
250|AT9xxx|Kx|6|7|AK|Hope the queen-jack are doubleton together.
251|ATxxxx|K9|5|82|LN
252|AKT9x|xxx|5|22|FT|West must hold QJxx, QJx, or QJ.
254|AK8xx|Txx|4|82|ALT
259|AKT9|xxxx|4|24|FT
260|AK8x|Txxx|4|7|AK|Hope the queen-jack are doubleton together.
261|AT98|Kxxx|3|94|RT8|Run the ten; if East shows an honor, finesse the eight next; if the ten loses, cash the king. With East likely short, finessing the ten first and cashing the ace if it loses is an alternative.
262|ATxx|K9xx|4|7|AK
263|ATxx|K8xx|4|7|AK
264|ATxx|Kxxx|4|7|AK
265|AKT9xx|xxx|6|46|AEFT|Cash the ace; finesse the ten if East drops an honor.
269|AKT9x|xxxx|5|46|AEFT
270|AK9xx|Txxx|5|46|AEFN|Cash the ace; finesse the nine if East drops an honor.
271|AK8xx|Txxx|5|41|AK
272|ATxxxx|K9xx|4|100|LNT
274|KQJ9|x|3|50|FN
275|KQJ98|x|4|36|KQJ
276|KQJ9x|x|4|31|FN
277|KQJ9|xx|3|55|KFN
278|KQ9x|J8|3|51|LJR8
279|KQ9x|Jx|3|51|LJFN
280|KQxx|J9|3|50|FN
281|KQJ9xx|x|5|52|KQJ
282|KQJ98|xx|4|61|LKLQ
283|KQJ9x|xx|4|58|LKLQ
284|KQJxx|9x|4|44|LKLQ
287|KQxxx|J9|4|42|FN
288|KQJ9|xxx|3|78|KQJ
289|KQ9x|Jxx|3|62|LQJK|If the queen loses, cash the jack and then the king; if it wins, lead to the king and then the jack.
290|KQxx|J9x|3|56|LKLJ
291|KQxx|Jxx|3|45|LKLQ
292|K9xx|QJx|3|67|QJK
293|Kxxx|QJ9|3|63|LQLJ
294|KQJ9xxx|x|6|76|KQJ
295|KQJxxx|9x|5|76|KQJ
296|KQxxxx|J9|5|76|LJLK
297|KQT7x|Jxx|4|98|LJ|Lead to the jack first; this fails only if West is void.
298|KQ9xx|J8x|4|88|LKLJ
299|KQ9xx|Jxx|4|88|LKLJ
302|KQJ9|xxxx|3|90|KING|Lead to the king first in case West has the singleton ace.
303|KQ9x|J8xx|3|92|LKLJ
304|KQ9x|Jxxx|3|90|LKLJ
305|KQ8x|Jxxx|3|78|LJ
306|KQ7x|J9xx|3|87|LKLQ|Against a defender who will not falsecard from A108x, the book adds a conditional jack play if East drops the eight.
307|KQxx|J9xx|3|87|LKLQ
308|KQ9xxx|J8x|5|100|LK
309|KQ8xxx|Jxx|5|95|LJ|Fails only if West is void.
310|KQ9xx|J8xx|4|100|LK
311|KQ8xx|Jxxx|4|95|LJ
313|AQT|xx|3|24|FT|West must hold the king and jack.
314|AQ9|xx|2|63|FNFQ
316|ATx|Qx|2|74|LQFT
318|Qxx|AT|2|52|FT
319|AQT98|x|5|1|FQ|West must hold the king-jack doubleton.
320|AQT9|xx|4|5|FT|West must hold KJ or KJx.
323|AT9x|Qx|3|24|LQFN
325|Q9xx|AT|3|23|FTAQ
326|Qxxx|AT|2|68|FTAKQ|If the ten loses to the jack, cash the ace; if the king has not appeared, play small from the queen.
327|AQT|xxx|3|24|FT
328|AQ9|xxx|2|63|FNFQ
329|AQx|Txx|3|1|FQ|West must hold the king-jack doubleton.
332|ATx|Qxx|2|74|LQFT
334|AQT9xx|x|6|2|FQ|West must hold the king-jack doubleton.
335|AQT9x|xx|5|9|FT
336|AQ98x|xx|4|33|FNFQ
338|AT9xx|Qx|4|36|RQFT|If the queen loses, finesse the ten. Leading small to the ten followed by running the queen is another recommended option.
340|AQT9|xxx|4|24|FT
341|AQT8|xxx|4|11|F8
342|AQTx|xxx|4|7|FT|West must hold KJx.
343|AQ98|xxx|3|50|F8FN
344|AQ9x|xxx|3|32|FNFQ
346|AQxx|xxx|3|18|ALQ|Finessing the queen is also recommended for this target.
347|AT98|Qxx|4|1|RQ|Hope East has the singleton jack.
348|AT9x|Q8x|4|1|RQ
352|Axxx|QT9|3|50|FTKFN|If the ten loses to the king, finesse the nine; if it loses to the jack, run the queen; if East plays the king initially, finesse the ten next.
353|QT98|Axx|4|1|ACE|Hope East has the singleton king.
354|Qxxx|AT9|3|68|FTFN
355|Qxxx|ATx|3|26|LQFT
356|T987|AQx|4|9|RT|Hope East has KJ or KJx.
357|T9xx|AQx|4|2|FQ
358|AQT9xxx|x|7|3|FQ
359|AQT9xx|xx|6|14|FT
360|AQxxxx|Tx|4|93|LTFQ
361|AT9xxx|Qx|5|60|RQFJ|Run the queen; if it loses, finesse the jack next (the jack is a missing card to finesse against).
363|Qxxxxx|AT|5|47|FT
364|AQT9x|xxx|5|22|FTFN
365|AQT8x|xxx|5|16|FT
366|AQTxx|xxx|5|14|FT
367|AQ9xx|Txx|5|14|LN|Running the ten is another recommended option.
368|AQ9xx|xxx|4|50|FNFQ
369|AQxxx|Txx|5|3|FQ
370|AQxxx|xxx|4|34|ALQ|A queen finesse is also listed for this target.
373|A97xx|QT8|5|3|RQ
374|A9xxx|QT8|5|3|RQ
375|A9xxx|QTx|4|62|LT RQ|If the ten loses to the jack, run the queen next. Additional chances arise if East plays the king from Kx.
376|Axxxx|QT9|4|60|RQRT|Base figure assumes defenders can falsecard; the book gives additional chances against predictable defense.
378|QT9xx|A8x|5|3|LA
379|QT9xx|Axx|5|3|ACE
380|Qxxxxx|ATx|3|96|ALT
381|Txxxxx|AQx|5|3|FQ|East must hold king-jack only.
382|AQT9|xxxx|4|24|FT
383|AQT8|xxxx|4|16|FT
384|AQ9x|xxxx|3|52|FNFQ
385|AQxx|Txxx|4|3|FQ|West must hold king-jack doubleton.
386|AQxx|xxxx|3|34|ALQ|A queen finesse is also recommended for this target; a separate conditional line applies if East never falsecards from Jx.
387|AT98|Qxxx|4|3|RQ|Cashing the ace hoping for West's singleton king is also listed.
388|AT9x|Q8xx|4|3|RQ
389|AT9x|Qxxx|3|73|FTFN|Leading the queen and finessing the ten if it loses is also recommended, particularly with East likely short.
390|ATxx|Q9xx|3|69|ALN|Against defenders who play the king from Kx, the book gives a different conditional line.
391|ATxx|Qxxx|3|50|ALQ
392|Axxx|QT9x|4|3|ACE|Hope West holds the singleton king.
393|Axxx|QTxx|2|90|ALT|Leading toward the queen is an alternative.
394|AQT9xxxx|x|8|20|FQ
395|AQTxxxx|xx|7|27|FQ
396|AQxxxxx|Tx|7|20|FQ
397|AT98xxx|Qx|7|6|RQ
398|AT9xxxx|Qx|7|6|RQ
399|QT9xxxx|Ax|7|6|ACE
400|Qxxxxxx|AT|5|100|FT
401|AQTxxx|xxx|6|27|FQ
402|AQxxxx|Txx|6|20|FQ
403|AQxxxx|xxx|6|20|FQ
404|AT9xxx|Qxx|6|6|RQ
405|ATxxxx|Qxx|5|78|ALQ
406|Axxxxx|QT9|6|6|RQ|Alternatively, cash the ace hoping West holds the singleton king.
407|Axxxxx|QTx|6|6|ACE
408|QT9xxx|Axx|6|6|RQ
409|Q8xxxx|AT9|6|6|ACE
410|Qxxxxx|ATx|5|78|ALQ
411|Txxxxx|AQx|6|20|FQ
412|AQTxx|xxxx|5|27|FQ
413|AQxxx|Txxx|5|20|FQ
414|AQxxx|xxxx|5|20|FQ
415|AT9xx|Q8xx|5|6|RQ
416|AT9xx|Qxxx|5|6|RQ
417|ATxxx|Q9xx|5|6|RQ
418|ATxxx|Qxxxx|4|78|ALQ
419|Axxxx|QT98|5|6|RQ
420|Axxxx|QT9x|5|6|RQ
421|AQTxx|xxxxx|5|39|FQ
422|AQxxx|T98xx|5|39|TQ|Lead the ten and play the queen; West may be tempted to cover with KJx.
423|AT9xx|Qxxxx|5|26|ACE|Hope to drop the singleton king.
424|AQTxxx|xxxxx|6|52|ACE|The book slightly favors this over a queen finesse.
425|KQT9|x|3|11|FT
427|KTx|Qx|2|50|LQFT
428|Kxx|QT|2|50|FT
429|KQT98|x|4|18|FT|Hope West holds AJx, Jxx, AJ, Jx, or J.
430|KQT9x|x|4|14|FT
431|KQT9|xx|3|50|FT
432|KQ98|xx|3|5|FN|Hope West holds AJ10, J10x, or J10.
434|KQT|xxx|2|55|LKLQ|Base figure assumes East ducks the king when holding the ace; predictable defense creates an alternative continuation.
435|KTx|Qxx|2|51|LQFT
436|KQxxxxx|-|5|36|DUCKK|Duck one round, then play the king; leading the king immediately is also listed for this target.
437|KQT8xx|x|5|21|FTD|If West plays the jack, duck the next round.
438|KQT9x|xx|4|42|FT|Base figure assumes good defense; if East will not duck with Axx, the book gives a different conditional line.
439|KQ98x|xx|4|21|LKLQ
440|KQxxx|Tx|4|18|LKLQ
441|KQT9|xxx|3|51|KFT|Assumes East ducks about half the time with Ax or Axx; different continuations exploit predictable defense.
442|KQ98|xxx|3|24|FN
443|KT9x|Qxx|3|53|LQFT
444|KTxx|Q9x|3|31|LQFT
445|Kxxx|QT9|3|50|FT
446|Kxxx|QTx|3|19|LTLQ
448|KQxxxxxx|-|6|73|DUCKKQ|Duck once in case the ace is singleton, then play king and queen.
449|KQTxxxx|x|6|34|FT
450|KQxxxxx|x|6|14|LK|Hope West has the ace doubleton.
452|KQxxxx|Tx|5|34|LKLQ
453|KQTxx|xxx|4|55|KFT|East should duck about half the time with Ax. The book supplies higher success figures against predictable defenders.
455|Kxxxx|QT9|4|48|FT
456|Kxxxx|QTx|4|37|LKFT
457|KQTx|xxxx|3|57|KFT|East should duck about half the time with Ax; different continuations exploit always-duck or always-win defense.
458|KTxx|Qxxx|3|40|LQFT
460|Kxxx|QT98|3|56|LQRT|Leading to the king followed by a ten finesse is an alternative.
461|Kxxx|Qxxx|3|14|HONORDUCK|Lead toward either honor and duck the next round, hoping the appropriate defender has the doubleton ace.
462|KQ8xxxx|Tx|6|72|LKLQ
463|KQT9x|xxxx|4|77|KLOSEQ|If the king loses to the ace, lead toward the queen next.
465|K9xxx|Qxxxx|4|53|LQFN|If East plays an honor, finesse the nine next.
466|K8xxxx|QTxx|5|89|LK|Fails only if East is void. Similar principles apply to other distributions of the ten cards.
467|AJT9|x|3|7|FJA
468|AJT|xx|2|76|FJFT
469|AJ9|xx|2|37|FNFJ|Even if West inserts a high honor initially, continue with the nine finesse: good defenders falsecard from K10x and Q10x.
470|AJTxxx|-|4|10|ALOW|Hope the king-queen are doubleton or tripleton together.
471|AJT98|x|4|14|FJA
472|AJT9|xx|3|50|FJFT
473|AJ9x|xx|3|1|FJ|West must hold KQ10 only.
475|AJT|xxx|2|76|FJFT
476|AJ9|xxx|2|38|FNFJ|Continue the nine finesse if West shows a high honor initially; predictable defenders who split honors and never falsecard may permit a different play.
479|Axx|JT9|2|76|RJRT
480|JTxxxx|A|5|3|ALOW|Hope the king-queen are doubleton together.
481|AJT9xx|x|5|23|FJA
482|AJT9x|xx|4|53|FJFT
483|AJ9xx|xx|4|12|FNFJ
484|AJT9|xxx|3|76|FJFT
485|AJTx|xxx|3|45|FJFT
486|AJ98|xxx|3|37|F8FN
487|AJ9x|xxx|3|22|FNFJ
488|AJ8x|Txx|3|26|L8T|Lead small to the eight; if it loses to a high honor, lead the ten and play the ace unless West shows the nine. Defender-specific variations have different figures.
489|AJxx|Txx|3|9|LJ|Hope West has KQ or KQx.
490|A987|Jxx|3|6|RNRJ|Run the nine; if it loses to a high honor in West, run the jack next, hoping East has 10 or 10x. Assumes expert falsecards.
491|Axxx|JT9|3|28|RJRT
492|Jxxxx|ATx|3|9|LTA|Hope East has KQ or KQx.
493|AJT9xxx|x|6|43|FJA
494|AJTxxx|9x|5|60|LTRN|Do not lead the nine for the first finesse: West may have a singleton honor.
496|AJxxxx|Tx|5|24|LTFJ|Running the ten and leading toward the jack next is another option.
498|A9xxxx|Jx|5|7|LJ|Hope East holds K10 or Q10.
499|AJTxx|xxx|4|63|FJFT
500|AJ9xx|xxx|4|33|FNFJ|Base figure assumes effective falsecards. The book gives extra chances against defenders who never falsecard from 10xx.
501|AJ87x|Txx|4|42|RT8J|If the ten is covered, lead to the eight next; if it loses to East, finesse the jack next. Defensive-behavior variations change the figure.
502|AJxxx|Txx|4|37|LJA
504|Axxxx|JT9|4|54|RJRT
505|JT9xx|Axx|4|60|RJRT
506|AJT9|xxxx|3|76|FJFT
507|AJTx|xxxx|3|65|FJFT
508|AJ9x|xxxx|3|35|LNFJ|If defenders never falsecard from 10xx, the book gives an additional conditional ace play.
510|AJxx|Txxx|3|37|FJA
511|A987|Jxxx|3|13|RNJA|Run the nine; if a high honor wins in West, run the jack; if East shows a high honor, cash the ace. Defender-specific variations differ.
512|AJT9xxxx|x|7|66|ACE|Finessing the jack and then cashing the ace is another recommended option.
513|AJT9xxx|xx|6|76|FJFT
515|A87xxxx|JT|6|47|RJA|Cashing the ace after running the jack gains a trick when East has the singleton nine.
516|AJTxxx|xxx|5|76|FJFT
517|AJ9xxx|xxx|5|57|FNFJ|Base figure assumes defenders can falsecard from K10x, Q10x, and 10x. Predictable defense creates extra chances.
518|AJxxxx|Txx|5|66|LJ|Alternatively cash the ace and lead small to either honor.
519|A9xxxx|Jxx|5|53|ALJ
520|Axxxxx|JT9|5|71|RJRT
521|AJT9x|xxxx|4|76|FJFT
522|AJ9xx|xxxx|4|57|FNFJ|Base figure assumes expert falsecards; predictable defense creates extra chances.
523|AJxxx|Txxx|4|66|FJ|Alternatively cash the ace and lead small toward either honor.
524|A9xxx|Jxxx|4|53|ALJ
525|Axxxx|JT98|4|76|RJRT
526|AJTxx|xxxxx|4|89|LJ|Lead toward the jack in case East is void; similar principles apply to other distributions of the ten cards.
527|KJ9|xx|2|24|FNFJ|Finessing the jack then the nine is an equivalent alternative.
528|KJT9|xx|3|18|FJFT
529|KJ98|xx|3|5|F8|West must hold AQ10, Q10x, or Q10.
530|Kxxx|J9|2|25|FJ|Finessing the nine is another recommended option.
531|KJ9|xxx|2|25|FJ|Finessing the nine is an equivalent option for this target.
532|KJx|xxx|2|24|LJ|Hope West holds both ace and queen.
533|K98|Jxx|2|1|LK|Hope West holds AQ doubleton or the singleton queen.
534|Kxx|J9x|2|1|LK|Hope West holds ace-queen doubleton or the singleton queen.
535|Kxx|Jxx|2|1|LK|Hope West holds ace-queen doubleton.
536|KJ98|xxx|3|24|F8|West must hold queen and ten.
537|KT8x|Jxx|3|20|F8
538|KTxx|Jxx|3|9|FT|Hope West has AQ or AQx.
539|K987|Jxx|3|1|RJ|Hope East has the singleton ten.
540|Kxxx|JTx|2|75|LJLT
541|Kxxx|J9x|2|47|LNCOND|Lead small to the nine. If East plays the ten or queen, lead small away from the king next; otherwise lead toward the king.
542|Kxxx|Jxx|2|26|LJLK|Unless East shows the queen, follow with a lead toward the king. Leading king then jack is another option, particularly with West likely short.
543|KT8xx|Jxx|4|25|LTCOND|Repeat the lead to the ten if West wins the ace. If the ten holds, lead to the king; if it loses to the queen, play the jack; if it loses to the ace or East follows with the nine, finesse the eight.
544|K98xx|Jxx|4|3|LK|West must hold AQ only.
545|Kxxxxx|JTx|4|3|LK|West must hold AQ only.
546|Kxxxxx|J9x|4|3|LK|West must hold the AQ doubleton.
547|KJ98|xxxx|3|27|F8
548|KT8x|Jxxx|3|27|RJ8|If the jack is covered, finesse the eight next.
549|K987|Jxxx|3|6|LK|West must hold AQ doubleton or the singleton queen.
551|Kxxx|JTxx|3|3|LK|West must hold AQ doubleton.
552|Kxxx|J9xx|3|3|LK
553|Kxxx|Jxxx|3|3|LK
554|KJ9xx|xxxx|4|33|LJ
555|KJxxx|xxxx|4|33|LJ
556|K987x|Jxxx|4|27|LK
557|Kxxxx|JT98|4|50|RJ
558|Kxxxx|JTxx|4|33|LK
559|KJxxxx|Txxx|5|63|FJ
560|Kxxxxx|JT9x|5|63|RJ
561|AT98|x|2|25|FTA
562|AT98x|x|3|16|FTA
563|AT98|xx|2|77|FTFN
564|AT98xx|x|4|65|FTA
565|AT98x|xx|3|74|FTFNA
566|AT98|xxx|2|89|F89T
567|AT9x|xxx|2|68|FTFNA
568|ATxx|9xx|2|51|LNACOND|If the nine loses to West, cash the ace next. If East shows an honor initially, run the nine and finesse the ten next.
569|AT98xxx|x|5|85|ACE|Cash the ace in case East has a singleton honor.
570|AT98xx|xx|4|90|FTFN
571|AT98x|xxx|3|92|FTFN
572|ATxxx|9xx|3|85|ALN
573|A87xx|Txx|3|71|RT|Alternatively lead small to the ten, in case East has the singleton nine.
574|AT98|xxxx|2|92|FTFN|Fails only when West is void or has a small singleton.
575|AT98xxxx|x|7|41|ACE|Hope for a 2–2 division.
576|AT98xxx|xx|6|41|ACE
577|ATxxxx|9xx|5|41|ACE
578|ATxxx|9xxx|4|41|ACE
579|QJ98|x|2|11|F8QJ|If the finesse loses to the ace or king on either side, lead the queen and jack next.
580|QJ9|xx|1|78|LQLJ
581|Q9x|Jx|1|62|LJFN|Finesse the nine if the jack loses to West.
582|Qxx|J9|1|51|FN
583|QJ98|xx|2|51|FN
585|QJ9|xxx|1|79|LQLJ
586|Q9x|Jxx|1|64|LJFN
587|Qxx|Jxx|1|49|HONORS
588|QJ9xx|xx|3|38|LQLJ
589|QJxxx|9x|3|30|LQLJ
590|QJ98|xxx|2|63|LQFN
591|QJ9x|xxx|2|55|LQFN
592|QJxx|9xx|2|49|LQLJ
593|QJxx|xxx|2|45|LQLJ
594|Q98x|Jxx|2|56|LJCOND|If West wins, finesse the nine next; if East shows an honor initially, lead toward the jack again.
595|Qxxx|J9x|2|33|LNQJ|If a high honor in West wins, lead toward the queen; otherwise lead toward the jack.
596|Qxxx|Jxx|2|16|HONORS|Hope for AKx in either defender or AK doubleton with the appropriate defender.
597|QJT6xx|8x|4|85|LQLJ
598|QJ987|xxx|3|75|LQFN
599|QJxxxx|xx|3|63|LQLJ
600|QT96x|Jxx|3|98|JACK|Lead the jack in case East is void.
601|Qxxxx|J9x|3|48|FNJ|If the nine wins, lead toward the jack; if East inserts an honor, finesse the nine next.
602|QJ98|xxxx|2|77|LQFN
603|Q987|Jxxxx|2|66|LJFN
604|Q9xx|Jxxxx|2|64|LJFN
605|Qxxx|Jxxxx|2|37|HONORDUCK|Lead toward queen or jack; if it loses, duck the next round.
606|QJ7xxxx|9x|5|84|LQLJ
607|Qxxxxxx|J9x|4|83|FN|Fails only with AK10x, AK10, or singleton ten in West.
608|QJ8xx|T7xx|3|100|LQ|Lead small toward the queen, protecting against a void in either defender.
609|QJxxx|xxxx|3|83|LQLJ
610|Q9xxx|Jxxxx|3|83|LJLQ|Finessing the nine is also recommended and is better with West likely short.
611|KT9|xx|1|78|FTFN
612|KTx|xx|1|63|FTLK
613|KT98|xx|2|50|FTFN
614|KT9|xxx|1|79|FTFN
615|KT98|xxx|2|76|F8FN
616|KT9x|xxx|2|61|FNFT
617|KTxx|9xx|2|37|LTLK
618|KTxx|xxx|2|32|LTLK
619|K987|xxx|2|18|LNLK|Leading to the king hoping for ace and two others in West is another option.
620|Kxxx|xxx|2|18|DUCKK|Leading toward the king hoping West holds ace and two others is an alternative.
621|KT9xx|xxx|3|75|FTFN
622|KTxxx|9xx|3|63|FTLK
623|KT98|xxxx|2|83|F8FN
624|KTxx|xxxx|2|52|FTLK
625|Kxxx|xxxx|2|34|LK|Preferably duck one round first.
626|KT9xxx|xxx|5|20|LK|Hope West holds the doubleton ace.
627|KTxxxx|9xx|5|20|LK
628|K8xxxx|Txx|5|20|LK
629|Kxxxxx|xxx|5|20|LK
630|K9xxx|xxxx|4|20|LK
631|K8xxx|Txxx|4|20|LK
632|QT98|x|2|2|FT|Hope West holds J, AJ, KJ, or Jx.
633|QTx|xx|1|37|FTLQ
634|QT98|xx|2|18|FTFN
635|QTxx|xx|2|1|LQ|West must hold AKJ only.
636|QT9|xxx|1|51|FTFN
637|QTx|xxx|1|38|FTLQ
638|QTxxx|xx|3|12|LTLQ
639|QTxx|xxx|2|22|LTLQ
640|Q987|xxx|2|7|LQ
641|Qxxx|T9x|2|7|LQ|West must hold AKx or AKJ.
642|Qxxx|Txx|2|7|LQ
643|QTxxx|xxx|3|33|FTLQ
644|Qxxxx|Txx|3|20|LQCOND|If West shows the jack, cover with the queen and duck next; if West shows ace or king initially, lead toward the queen again.
645|Qxxxx|xxx|3|14|LQ
646|QTxx|xxxx|2|35|FTLQ
647|Qxxx|Txxx|2|20|LQTL|Lead small to the queen, then to the ten unless West has shown the jack.
648|Qxxx|xxxx|2|14|LQ
649|QT9xx|xxxx|3|70|FT
650|Qxxxx|xxxx|3|53|LQ|Ducking one round before leading to the queen is also recommended.
651|JT8x|xxx|1|73|LJLT|After the jack, either lead to the ten or finesse the eight.
652|JTxx|xxx|1|68|LJLT
653|Jxxx|TTxx|1|69|LTDJ|PLACEHOLDER: excluded; the printed lower holding is 10 10 x x and needs visual review.
654|Jxxxxx|Txx|2|88|LTLJ|If the ten loses to West, lead toward the jack.
655|JTxx|xxxx|1|84|LJLT
656|Jxxx|Txxx|1|92|HONORS|Lead to the jack or ten; if it loses, lead small toward the other honor.
`;
const strategies = {
 TOP:'Cash the top honors.', JACK:'Lead the jack.', QUEEN:'Cash the queen first.', ACE:'Cash the ace first.', KING:'Play the king first.',
 FT:'Finesse the ten.', FN:'Finesse the nine.', FJ:'Finesse the jack.', FQ:'Finesse the queen.', F8:'Finesse the eight.',
 QFT:'Cash the queen, then finesse the ten.', QRT:'Cash the queen, then run the ten.', KQA:'Cash the king and queen; if both defenders follow, cash the ace.', AQK:'Cash the ace, queen, and king.', AQ:'Cash the ace and queen.',
 LT:'Lead small toward the ten.', LJFN:'Lead small toward the jack, then finesse the nine.', LN:'Lead small toward the nine.', FNFJ:'Finesse the nine, then the jack.', KFJ:'Cash the king, then finesse the jack.', AFT:'Cash the ace, then lead small to finesse the ten.', AFJ:'Cash the ace, then finesse the jack.', ALJ:'Cash the ace, then lead small toward the jack.', ARJ:'Cash the ace, then run the jack.', RJ:'Run the jack.', AK:'Cash the ace and king.', KA:'Cash the king, then the ace.', COVER:'Lead small toward dummy and cover West’s card.', ALQ:'Cash the ace, then lead small toward the queen.', LTLQ:'Lead small to the ten, then small to the queen.', LTLK:'Lead small to the ten, then small to the king.', LQ:'Lead small toward the queen.', LK:'Lead small toward the king.', LJ:'Lead small toward the jack.', FQA:'Finesse the queen, then cash the ace.', RQ:'Run the queen.', RQJ:'Run the queen and cash the jack if covered; otherwise lead the jack next.', LQLJ:'Lead toward the queen, then toward the jack.', LQLJX:'Lead to the queen and jack.', HONORS:'Lead toward one honor, then back toward the other.', LJLQ:'Lead toward the jack, then toward the queen.',
 FJA:'Finesse the jack, then cash the ace.', FJFT:'Finesse the jack, then finesse the ten.', FTFN:'Finesse the ten, then finesse the nine.', FTFNA:'Finesse the ten and nine, then cash the ace.', FTA:'Finesse the ten, then cash the ace.', FTLQ:'Finesse the ten, then lead toward the queen.', FTLK:'Finesse the ten, then lead toward the king.', F8FN:'Finesse the eight, then the nine.', FNFT:'Finesse the nine, then the ten.', LTLJ:'Lead small to the ten; if West wins, lead toward the jack.', LJLT:'Lead toward the jack, then toward the ten.', LJR8:'Lead toward the jack, then run the eight.', KFN:'Lead toward the king, then finesse the nine.', KQJ:'Play the king, queen, and jack.', LKLQ:'Lead toward the king, then toward the queen.', LKLJ:'Lead toward the king, then toward the jack.', LJLK:'Lead toward the jack, then toward the king.', QJK:'Lead toward the queen and jack, then play the king.', LQFN:'Lead small toward the queen; if it loses, finesse the nine.', LQFT:'Lead small toward the queen, then finesse the ten.', FNFQ:'Finesse the nine, then the queen.', F8QJ:'Finesse the eight; if it loses to ace or king, lead the queen and jack next.', F89T:'Finesse the eight, nine, and if necessary the ten.',
 RT:'Run the ten.', RJRT:'Run the jack, then the ten.', RJA:'Run the jack, then cash the ace.', RQFT:'Run the queen; if it loses, finesse the ten.', RQRT:'Run the queen; if it loses, run the ten.', LQRT:'Lead toward the queen, then run the ten.', LJA:'Lead small toward the jack, then cash the ace.', LNFJ:'Lead small toward the nine, then finesse the jack.', LTRN:'Lead small to the ten, then run the nine.', LTFJ:'Lead small to the ten, then finesse the jack.', LTA:'Lead small to the ten, then cash the ace.', ALN:'Cash the ace, then lead small to the nine.', ALT:'Cash the ace, then lead small to the ten.', LNT:'Lead small toward the nine or ten.', DUCKK:'Duck one round, then lead toward the king.', DUCKKQ:'Duck once, then play the king and queen.', KFT:'Lead to the king and finesse the ten next, whether the king wins or loses.', LKFT:'Lead small to the king, then finesse the ten.', HONORDUCK:'Lead toward an honor, then duck the next round.', ALOW:'Cash the ace, then lead low from the jack-ten.', TQ:'Lead the ten and play the queen.', LQJK:'Lead to the queen; if it loses, cash the jack then king; if it wins, lead to king then jack.',
 'RJF N':'Run the jack; if covered, finesse the nine next.', RJ8:'Run the jack; if covered, finesse the eight next.', RJK9:'Run the jack; if West covers with the king, win the ace and lead to the nine.', RJ8X:'Run the jack and finesse the eight.', LQCOND:'Lead small to the queen and adjust to West’s first honor.', LQTL:'Lead small to the queen, then to the ten unless West shows the jack.', LNACOND:'Lead small to the nine; if West wins, cash the ace; if East shows an honor, run the nine then finesse the ten.', LQFNX:'Lead to the queen, then finesse the nine.', L8T:'Lead to the eight; if a high honor wins, lead the ten and use West’s nine to choose the continuation.', RT8J:'Run the ten; if covered, lead to the eight; if East wins, finesse the jack.', RNJA:'Run the nine; if West wins with an honor, run the jack; if East plays an honor, cash the ace.', RNRJ:'Run the nine; if West wins with a high honor, run the jack.', FTAQ:'Finesse the ten, then play the ace and queen.', FTAKQ:'Finesse the ten; after losing to the jack cash the ace, then play small from the queen if the king has not appeared.', FTKFN:'Finesse the ten and choose the next finesse according to which honor wins.', 'LT RQ':'Lead small to the ten; if it loses to the jack, run the queen.', LTFQ:'Lead small to the ten, then finesse the queen.', RQFJ:'Run the queen; if it loses, finesse against the jack next.', AEFT:'Cash the ace; finesse the ten if East drops an honor, otherwise cash the king.', AEFN:'Cash the ace; finesse the nine if East drops an honor, otherwise cash the king.', RT8:'Run the ten; finesse the eight if East shows an honor, or cash the king if the ten loses.', ALQLJ:'Cash the ace, then lead toward the queen and jack.', LAT:'Lead toward the ace, playing it unless East shows the ten; then lead to the queen and jack.', FQJN:'Finesse the queen; if it loses, cash the jack; if it holds, finesse the nine.', KLOSEQ:'Lead toward the king; if the ace wins, lead toward the queen.', LQFN:'Lead to the queen; if it loses, finesse the nine.', LQCOND2:'Lead small toward the queen.', LNQJ:'Lead small to the nine; if West wins with a high honor, lead to the queen, otherwise to the jack.', LJCOND:'Lead to the jack; if West wins finesse the nine, but if East shows an honor lead to the jack again.', FNJ:'Finesse the nine; if it wins lead to the jack, and if East inserts an honor finesse the nine next.', LNCOND:'Lead small to the nine and choose the next direction from East’s honor.', LTCOND:'Lead small to the ten and choose the next play according to the winning honor.', FTD:'Finesse the ten; if West plays the jack, duck the next round.', LTDJ:'Lead small to the ten; if West wins, duck once then lead to the jack.'
};
function topic(n){if(n<8)return 'Missing no honors';if(n<48)return 'Missing the jack';if(n<137)return 'Missing the queen';if(n<239)return 'Missing the king';if(n<274)return 'Missing queen and jack';if(n<312)return 'Missing the ace';if(n<425)return 'Missing king and jack';if(n<467)return 'Missing ace and jack';if(n<527)return 'Missing king and queen';if(n<561)return 'Missing ace and queen';if(n<579)return 'Missing king, queen and jack';if(n<611)return 'Missing ace and king';if(n<632)return 'Missing ace, queen and jack';if(n<651)return 'Missing ace, king and jack';return 'Missing ace, king and queen';}
strategies.LA='Lead small toward the ace.';
strategies.LNLK='Lead toward the nine, then toward the king.';
const questions=rows.trim().split('\n').map(line=>{const [id,north,south,target,probability,strategy,note='']=line.split('|');if(!strategies[strategy])throw Error('Missing strategy '+strategy);return {id,north,south,target:+target,probability:+probability,play:strategies[strategy],note,topic:topic(parseInt(id)),status:'manually_transcribed',strategy};}).filter(q=>!q.note.includes('PLACEHOLDER'));
// Clearly inferior lines, not near-tied or equivalent alternatives. Avoid presenting another
// listed valid line as a wrong answer. These intentionally test direction/order, not wording.
for(const q of questions){
 const has=rank=>(q.north+q.south).includes(rank);
 let wrong;
 if(q.strategy==='ACE' || q.strategy==='TOP'||q.strategy==='AK'||q.strategy==='KA'||q.strategy==='KQA'||q.strategy==='AQK'||q.strategy==='KQJ'||q.strategy==='LKLQ'||q.strategy==='LKLJ'||q.strategy==='LJLK'||q.strategy==='KING'||q.strategy==='QUEEN'){
   wrong=['Duck every round until neither hand has a card left in this suit.','Lead your lowest card each round and never play an honor, even when it could win.'];
 } else {
   wrong=['Cash every available top honor immediately, then play the remaining cards from the top down.','Duck every round until neither hand has a card left in this suit.'];
   // Some source entries explicitly allow cashing top honors as an alternative.
   if(['FJ','FQ','ALQ','RQ','LQ','LK','ALJ','FJA','RJ','RJA','FQA','LJ','FT','FN','LTLK','LQLJ','HONORS'].includes(q.strategy))wrong[0]='Lead your lowest card each round and never play an honor, even when it could win.';
 }
 q.distractors=wrong;
}
const source=JSON.parse(fs.readFileSync('minibridge-data/suit-combinations/source-ocr.json'));
const db={schemaVersion:1,title:'BTF Suit Combination Probability Testing',sourceEdition:6,sourcePhotoCount:source.pages.length,coverage:'Partial manually transcribed question bank; all 56 source pages archived as unverified OCR. Not a complete chapter transcription.',probabilityKind:'printed_rounded_percent',questions};
fs.writeFileSync('suit-combination-data.js','/* Generated by scripts/build-suit-combinations.mjs */\nwindow.BTF_SUIT_COMBINATIONS = '+JSON.stringify(db,null,2)+';\n');
fs.mkdirSync('minibridge-data/suit-combinations',{recursive:true});
fs.writeFileSync('minibridge-data/suit-combinations/database.json',JSON.stringify({...db,sourcePages:source.pages},null,2));
const path='minibridge-data/suit-combinations/database.sqlite';fs.rmSync(path,{force:true});
const sql=new DatabaseSync(path);sql.exec('CREATE TABLE metadata (key TEXT PRIMARY KEY,value TEXT); CREATE TABLE source_pages(photo INTEGER PRIMARY KEY,filename TEXT,library_file_id TEXT,ocr_text TEXT,status TEXT); CREATE TABLE questions(id TEXT PRIMARY KEY,north TEXT,south TEXT,target INTEGER,probability REAL,play TEXT,note TEXT,topic TEXT,status TEXT,distractors_json TEXT);');
const ps=sql.prepare('INSERT INTO source_pages VALUES(?,?,?,?,?)');for(const p of source.pages)ps.run(p.photo,p.filename,p.library_file_id,p.text,p.status);
const qs=sql.prepare('INSERT INTO questions VALUES(?,?,?,?,?,?,?,?,?,?)');for(const q of questions)qs.run(q.id,q.north,q.south,q.target,q.probability,q.play,q.note,q.topic,q.status,JSON.stringify(q.distractors));
sql.prepare('INSERT INTO metadata VALUES(?,?)').run('coverage',db.coverage);sql.close();
console.log(`${questions.length} quiz questions; ${source.pages.length} source pages; JSON and SQLite exported.`);
