<?php
/**
 * Daily Community Seeder for ShiaRishta
 *
 * Creates 2 community posts + 2-4 replies each, every day, across the
 * community rooms. Runs via GitHub Actions cron through
 * seed-daily-community-cron.php (SEEDER_CRON_KEY protected).
 *
 * Content pools below cover 50 days of posts without repetition; a
 * community_seed_log table tracks used items so nothing repeats within
 * a cycle. When the catalogue is exhausted the pool CYCLES: the used
 * log resets and items are re-used, each in a different room than its
 * last use, and a live-copy guard below makes a same-room duplicate
 * insert impossible even if the log and the posts table disagree. The
 * previous never-recycle rule silently inserted nothing for a month
 * (Nov–Dec 2026) while the workflow reported success daily — the cycle,
 * plus the workflow's insert-count check, exist so that cannot happen
 * again. Replies are generic-but-warm and fit most threads.
 */

// ── Configuration ──────────────────────────────────────────────
require_once __DIR__ . '/lib/db.php';

$AUTHORS = [
  'Fatima Z.', 'Ali R.', 'Zainab K.', 'Hassan M.', 'Maryam S.', 'Abbas J.',
  'Sakina R.', 'Ruqaya T.', 'Mehdi H.', 'Kulsum A.', 'Jafar S.', 'Tahira B.',
  'Sajjad H.', 'Nargis K.', 'Yusuf K.', 'Rabab S.', 'Kamran M.', 'Shazia A.',
  'Imran R.', 'Hina S.', 'Danish A.', 'Farah K.', 'Anonymous',
];

// [community_id, title, body, author] — 100 posts (two batches of 50), 50 days at 2/day
$COMMUNITY_POSTS = [
  ['parents', 'When did you start the rishta conversation with your daughter?', 'Our daughter just turned 24 and we are unsure whether to bring it up directly or wait for her to signal readiness. How did your family handle the first conversation?', 'Anonymous'],
  ['hyderabad', 'Best time of year for rishta meetings in Hyderabad?', 'With Muharram and Ramadan around the corner, families pause everything. When do serious rishta conversations actually happen here — after Ramadan?', 'Fatima Z.'],
  ['london', 'How do UK families verify a rishta from Pakistan?', 'We have a proposal from Lahore and everything looks good on paper. What practical steps did you take to verify — beyond the usual phone calls?', 'Ali R.'],
  ['dallas', 'Dallas Shia community events for singles?', 'Are there any halal, family-friendly events in DFW where young professionals can meet in a supervised setting? Not matchmaking pressure — just community.', 'Zainab K.'],
  ['reverts', 'Explaining Shia Islam to my Sunni family', 'Reverted two years ago. My family is Sunni and loving but confused about the differences. How did you explain it with love and without debates at the dinner table?', 'Yusuf K.'],
  ['newlywed', 'First Ramadan as a married couple — tips?', 'We married in December and this is our first Ramadan together. How did you split taraweeh, iftars with both families, and sleep schedules?', 'Maryam S.'],
  ['parents', 'Mehr: how much is reasonable in 2026?', 'We want something meaningful but not extravagant. What are families actually agreeing on these days, and how did you have the conversation without awkwardness?', 'Hassan M.'],
  ['dubai', 'Nikah in Dubai courts — recent experience?', 'Planning nikah in Dubai this year. For those who did it recently: which documents did the court actually ask for, and how long did attestation take?', 'Abbas J.'],
  ['toronto', 'Balancing two careers and a new marriage', 'Both of us work demanding jobs in Toronto. Newlyweds here — how do you protect couple time when both calendars are full?', 'Sakina R.'],
  ['all', 'Dua for finding a righteous spouse — which worked for you?', 'Beyond the well-known duas, are there specific amal or duas your family swears by? Sharing what brought barakah to your search.', 'Ruqaya T.'],
  ['parents', 'Should the wali meet the prospect before the families?', 'Our wali wants an initial conversation with the young man before involving both extended families. Is this common? How did it go for you?', 'Mehdi H.'],
  ['hyderabad', 'How to write a biodata that actually gets responses?', 'We have sent our daughter\'s biodata to five families and heard nothing. What makes a biodata stand out — photo, wording, length?', 'Kulsum A.'],
  ['london', 'Long-distance rishta: London to Karachi — worth it?', 'We live in London, the family is in Karachi. The match looks excellent on paper. Those who did the distance — what made it work or not?', 'Jafar S.'],
  ['dallas', 'Istikhara before saying yes — how to read the answer?', 'We did istikhara and feel... unclear. Scholars say the answer comes as ease or difficulty in the matter itself. How did you interpret yours?', 'Tahira B.'],
  ['reverts', 'Finding a Shia spouse as a revert sister', 'Sisters who reverted and then married — where did you meet your spouse, and how did you navigate family involvement when your own family isn\'t Muslim?', 'Anonymous'],
  ['newlywed', 'Merging two kitchens and two sets of expectations', 'Small thing, big arguments: whose family recipes, whose routines. How did you build YOUR household culture in year one?', 'Sajjad H.'],
  ['parents', 'Red flags in a prospect\'s family — what to watch?', 'Beyond the individual, the family dynamics matter. What patterns made you pause — controlling behaviour, money opacity, disrespect to elders?', 'Nargis K.'],
  ['dubai', 'Best masjid centres in Dubai for community networking?', 'New to Dubai and looking to plug into the Shia community properly. Which centres have active youth and family programs?', 'Rabab S.'],
  ['toronto', 'Winter weddings in Toronto — practical tips?', 'Planning a January nikah. Heating, daylight, guest travel in snow — what do we need to think about that summer couples don\'t?', 'Kamran M.'],
  ['all', 'What does "practicing" mean to you in a profile?', 'Every profile says "practicing" but it means different things to different families. What specific practices do you actually ask about?', 'Shazia A.'],
  ['parents', 'Talking to your son about lowering expectations', 'Our son\'s checklist is... extensive. How do you gently help young men distinguish between needs and wishlist items?', 'Imran R.'],
  ['hyderabad', 'Rukhsati customs in Hyderabad — what\'s essential?', 'Families here have so many customs around rukhsati. Which ones are religiously meaningful vs purely cultural? Trying to keep it simple.', 'Hina S.'],
  ['london', 'Shia-Sunni proposal in the family — navigating with adab', 'A Sunni proposal came for our Shia daughter. Both families are respectful. Those who navigated this — what conversations mattered most?', 'Danish A.'],
  ['dallas', 'Saving for mehr and wedding on a resident\'s salary', 'Medical resident here. How did you budget for mehr, wedding, and setting up a home without starting married life in debt?', 'Farah K.'],
  ['reverts', 'Learning namaz properly as a new Shia', 'Brothers — what resources actually taught you the Shia method correctly? Videos, books, a patient teacher? Still stumbling on the details.', 'Anonymous'],
  ['newlywed', 'In-laws visiting for a month — survival guide', 'Love them, but a month under one roof is testing us. Boundaries, routines, and keeping the peace — what worked for you?', 'Fatima Z.'],
  ['parents', 'When the rishta search takes years — keeping hope', 'Three years searching for our daughter. She is losing heart and so are we. How did long-search families keep faith and morale?', 'Ali R.'],
  ['dubai', 'Halal investment options for young couples in UAE?', 'Beyond the usual savings accounts — what sharia-compliant options have UAE couples actually used? Sukuk, gold, funds?', 'Zainab K.'],
  ['toronto', 'Raising kids Shia in a non-Muslim majority school', 'Our kids are the only Shia (only Muslim) kids in class. How do you build identity and confidence without making them feel othered?', 'Hassan M.'],
  ['all', 'The first meeting: who should be there?', 'Our family does first meetings with both families present. Others do smaller. What format led to the most honest, comfortable first conversation?', 'Maryam S.'],
  ['parents', 'Biodata photo: yes or no?', 'Some families insist on seeing a photo upfront; others find it inappropriate before serious interest. What is the adab here, and what worked for you?', 'Abbas J.'],
  ['hyderabad', 'Marja differences between families — dealbreaker?', 'We follow Sistani, they follow Khamenei. Elders are making it an issue. Is this a real compatibility concern or family politics?', 'Sakina R.'],
  ['london', 'Muharram majalis as a place to meet families?', 'Is it appropriate to notice/network for rishta purposes during majalis season? Where is the line between community and opportunism?', 'Ruqaya T.'],
  ['dallas', 'Explaining our timeline to desi aunties', 'We want a two-year engagement to finish training. The aunties are horrified. How do you hold a boundary kindly?', 'Mehdi H.'],
  ['reverts', 'Ramadan as a revert — what I wish I knew', 'First Ramadan after reverting was overwhelming in the best way. What advice would you give someone approaching their first?', 'Kulsum A.'],
  ['newlywed', 'Keeping romance alive with a newborn', 'Six months in with our first baby and we are ships passing at 3am. Couples who survived this phase — what actually helped?', 'Jafar S.'],
  ['parents', 'Second marriage for a widowed parent — our support', 'Our father, widowed two years, is considering remarriage. We want to support him well. How did your family handle this with grace?', 'Tahira B.'],
  ['dubai', 'Finding halal entertainment for family nights in Dubai?', 'Beyond malls — what do Shia families here actually do together on weekends? Looking for real recommendations.', 'Sajjad H.'],
  ['toronto', 'Dealing with rishta rejection gracefully', 'We have been on the rejecting side and it feels awful. What is the kindest, clearest way to decline a proposal?', 'Nargis K.'],
  ['all', 'Questions to ask in the first phone call?', 'Before families meet, there is usually a call. What are the 5 questions that actually reveal compatibility?', 'Yusuf K.'],
  ['parents', 'Should daughters work after marriage? Discussing upfront', 'We believe this must be agreed before nikah, not after. How did you raise it without it becoming a confrontation?', 'Rabab S.'],
  ['hyderabad', 'Simple nikah vs big wedding — Hyderabad edition', 'The pressure for a grand wedding is immense here. Families who chose simple — any regrets? Any pushback stories?', 'Kamran M.'],
  ['london', 'Teaching kids Urdu/Arabic in the UK', 'Our kids understand but won\'t speak. What actually worked — weekend school, home rules, media?', 'Shazia A.'],
  ['dallas', 'Mental health and the rishta search', 'The search is straining my mental health and nobody talks about it. How do you protect your peace during years of searching?', 'Imran R.'],
  ['reverts', 'My first Ashura — what to expect?', 'Reverted last year, missed Muharram. Attending my first majalis this year. What should I know beforehand to be respectful and prepared?', 'Hina S.'],
  ['newlywed', 'Joint vs separate finances — what did you choose?', 'We can\'t agree. One account, separate accounts, hybrid? What system actually reduced money fights?', 'Danish A.'],
  ['parents', 'Verifying employment and education claims', 'A proposal claims a senior role at a known firm. How do you verify discreetly without offending?', 'Farah K.'],
  ['dubai', 'Best time to visit families in Pakistan for rishta talks?', 'Planning a trip specifically for rishta meetings. Which months do families actually have time and energy?', 'Anonymous'],
  ['toronto', 'Snow-day childcare swaps between Shia families?', 'Any informal networks where families cover for each other during school closures? Trying to build our village.', 'Fatima Z.'],
  ['all', 'What made you say YES? (Share your story)', 'For the married members: what was the moment or quality that made you certain? Give the searchers some hope.', 'Ali R.'],
  // ── Batch 2 (2026-12-16): 50 fresh topics, none repeated from batch 1 ──
  ['parents', 'When a proposal goes silent — how long before you follow up?', 'We sent our son\'s biodata three weeks ago and heard nothing. One polite follow-up feels right, but how many is too many before you accept the silence as the answer?', 'Hassan M.'],
  ['parents', 'Helping your daughter heal after a broken engagement', 'Our daughter\'s engagement ended two months before the nikah. She is not ready to hear "the next one" yet. Parents who have walked this road — what actually helped your child?', 'Anonymous'],
  ['parents', 'A relative insists on checking "stars" before the rishta', 'An elder wants star-matching done before we proceed. Our marja\'s ruling is clear, but refusing without a family rift is the hard part. How did you handle it?', 'Imran R.'],
  ['parents', 'Your child wants to marry outside your culture — your experience?', 'Our son is serious about a sister from a different culture and background. The deen matches; the customs do not. Parents who navigated this — what mattered in the end?', 'Mehdi H.'],
  ['parents', 'Introducing your child through the majlis vs an app — what worked?', 'We have tried both routes for our daughter this year. Curious what other parents found: do majlis introductions still produce more serious proposals than the apps?', 'Kulsum A.'],
  ['parents', 'Both families clicked — but the couple did not', 'Everything looked perfect on paper and both families got along beautifully. The young people met and felt nothing. Do you gently encourage a second meeting or accept it?', 'Rabab S.'],
  ['parents', 'Who stands as wali for a bride whose father has passed?', 'Our niece lost her father young and we are arranging her rishta. For families in this position — how was the wali role handled, and by whom?', 'Abbas J.'],
  ['parents', 'Supporting a divorced son searching again — without the stigma', 'Our son is divorced and looking to remarry. Some proposals go quiet the moment it is mentioned. How do families present a second search with honesty and dignity?', 'Farah K.'],
  ['general', 'New here? Introduce yourself — where are you searching from?', 'A gentle welcome thread. Tell us your city, where you are in the search, and one thing you are hoping this community helps with. No biodata details, just people.', 'Zainab K.'],
  ['general', 'Gratitude thread: one blessing from your search this week', 'The search can feel like all waiting. Name one small blessing from this week — a kind reply, a lesson learned, a dua answered in an unexpected way.', 'Ruqaya T.'],
  ['general', 'One piece of rishta advice you would give your younger self', 'If you could sit with yourself at the very start of the search, what would you say? Married members and searchers both welcome.', 'Ali R.'],
  ['general', 'Books that changed how you think about marriage', 'Beyond the usual titles — which book (Islamic or not) genuinely reshaped how you approach nikah, family, or choosing a spouse? A line or two on why.', 'Tahira B.'],
  ['general', 'Small daily practices that strengthen a marriage', 'The big gestures get the attention, but couples keep mentioning small habits: a shared dua, tea together, a nightly check-in. What small practice carries your marriage?', 'Maryam S.'],
  ['general', 'What does a healthy engagement period look like?', 'Between the yes and the nikah there is this in-between season. How much contact, what boundaries, which conversations must happen in it? Share what your family does.', 'Shazia A.'],
  ['general', 'Moving cities for marriage — who here has actually done it?', 'New city, new job, no family nearby — many proposals quietly depend on one side relocating. Those who moved: what made it work, and what do you wish you had negotiated first?', 'Danish A.'],
  ['hyderabad', 'Old City or the new side — where do young couples settle in Hyderabad?', 'Families keep asking where a new couple should base themselves: near parents in the Old City, or near work in Gachibowli and HITEC City? Couples who chose — how is it going?', 'Fatima Z.'],
  ['hyderabad', 'Vetting a matchmaker in Hyderabad — what do you check?', 'Everyone knows a "rishta aunty" with a notebook of profiles. Before trusting one with your child\'s details, what do you verify — references, fees, how they share photos?', 'Sajjad H.'],
  ['hyderabad', 'Mangni (engagement) customs in Hyderabadi families — what is expected?', 'Our family is new to the mangni side of things. What is genuinely expected — rings, mithai, the size of the gathering — and what is optional show?', 'Hina S.'],
  ['hyderabad', 'Jahez expectations — how are Hyderabad families pushing back?', 'The list quietly grows: furniture, appliances, sometimes more. Families who drew a clear line at the start — how did you say it without poisoning the rishta?', 'Kamran M.'],
  ['hyderabad', 'Learning Dakhni for the in-laws — anyone else?', 'Marrying into a Hyderabadi family and my Urdu is textbook while theirs is pure Dakhni. Half the jokes fly over my head. What helped you actually pick it up?', 'Yusuf K.'],
  ['london', 'Registry office and mosque nikah in London — which order?', 'For couples who did both in London: did you do the civil ceremony before or after the nikah, and what paperwork did the registry office actually ask for?', 'Ali R.'],
  ['london', 'Renting as a new couple in London — areas near the community?', 'Newly married and flat-hunting. Which areas give you a Shia centre within reach without impossible rent? Zone compromises welcome.', 'Zainab K.'],
  ['london', 'Spouse visa to the UK — recent timelines and surprises?', 'If your spouse joined you in the UK recently: how long did the visa actually take, and what part of the process do you wish someone had warned you about?', 'Jafar S.'],
  ['london', 'Islamic home finance in the UK — real experiences?', 'Looking at halal alternatives to a conventional mortgage. Those who used an Islamic bank or home purchase plan in the UK — how did the costs and process compare?', 'Imran R.'],
  ['london', 'Eid gifts for your fiancé\'s family — UK etiquette?', 'First Eid during our engagement and I do not want to overdo or underdo the gifts for her family. What is normal here — and does it go both ways?', 'Danish A.'],
  ['dallas', 'DFW Shia centres with real young-family programs?', 'Settling in DFW with two small kids. Which centres have actual weekend programs for young families — not just majalis in Muharram?', 'Sakina R.'],
  ['dallas', 'Marriage license in Texas — the steps before the nikah?', 'For couples who married in Texas: which county office, what waiting period, and did the mosque need the license before performing the nikah?', 'Farah K.'],
  ['dallas', 'Modest dress through a Dallas summer — practical tips', 'Sisters, 100-degree summers and a professional wardrobe. Fabrics, layering tricks, and abaya-friendly offices — what actually works here?', 'Maryam S.'],
  ['dallas', 'DFW distances: how far is too far for a rishta?', 'Everything in DFW is a 45-minute drive. A great proposal is in Fort Worth, we are in Richardson. Couples who started long-distance-within-the-metroplex — did the drive matter?', 'Mehdi H.'],
  ['dallas', 'Halal caterers in DFW for a small nikah function?', 'Planning a 60-guest nikah and want proper desi food without a banquet-hall budget. Which caterers have you used for small functions?', 'Tahira B.'],
  ['dubai', 'Golden visa through marriage in the UAE — anyone done it?', 'My spouse may qualify for a golden visa and we are looking at what that changes for family sponsorship. Anyone who has been through the process recently?', 'Abbas J.'],
  ['dubai', 'Family flats in Dubai — areas within reach of the centres?', 'Moving out of a shared setup now that we are expecting. Which areas do Shia families cluster in, and what do rents actually look like this year?', 'Rabab S.'],
  ['dubai', 'Taking mehr gold out of Dubai — customs and safety?', 'Part of the mehr is gold bought here in Dubai and family wants it carried to Pakistan. What are the customs rules and the safe way people actually do this?', 'Sajjad H.'],
  ['dubai', 'Newly married in Dubai with no family nearby — building your circle', 'Both our families are back home. The first year felt quiet in a way we did not expect. Couples in the Gulf — how did you build a real support circle?', 'Hina S.'],
  ['dubai', 'Planning for school fees in Dubai — when do couples start?', 'Everyone warns that school fees here change the maths of family life. Couples a few years ahead of us: when did you start planning, and what do you wish you had known?', 'Kamran M.'],
  ['toronto', 'GTA renting near a Shia centre — realistic options?', 'We want to be near a centre but the rent map is brutal. Couples in the GTA: which neighbourhoods balance commute, community, and cost?', 'Hassan M.'],
  ['toronto', 'Spousal sponsorship to Canada — realistic 2026 timelines?', 'Files from couples who sponsored recently: how long from submission to landing, and which step took longer than the website suggested?', 'Nargis K.'],
  ['toronto', 'Toronto nikah venues that handle segregated seating well?', 'Looking for a venue that treats a segregated setup as normal, not a problem. Where did you hold yours, and how did the venue handle it?', 'Sakina R.'],
  ['toronto', 'Finding a Shia family doctor in the GTA?', 'New to the area and every clinic list is closed. How did you find a family doctor — and is there a community list anywhere?', 'Fatima Z.'],
  ['toronto', 'First home in the GTA on two incomes — how are couples managing?', 'Saving for a down payment while renting in the GTA feels impossible some months. Couples who bought recently: what did you cut, and for how long?', 'Yusuf K.'],
  ['reverts', 'Did you take a Muslim name after reverting?', 'Some reverts do, some keep their birth name, some use both in different rooms. What did you choose, and how did your family respond?', 'Yusuf K.'],
  ['reverts', 'Your first visit to a Shia mosque — what surprised you?', 'Not Muharram, just an ordinary first visit. The turbah, the duas after prayer, the warmth or the awkwardness — what do you remember most?', 'Kulsum A.'],
  ['reverts', 'Starting the rishta search as a revert in your thirties', 'I reverted at 33 and sometimes feel behind everyone. Reverts who searched later — how did you approach it, and what would you tell someone starting now?', 'Anonymous'],
  ['reverts', 'Prayer and wudu breaks at work — how do you handle it?', 'The logistics nobody explains: where to make wudu, how to ask for ten minutes without a speech. What has worked in your workplace?', 'Hina S.'],
  ['reverts', 'When your non-Muslim parent wants to attend your nikah', 'My mother wants to be there and I want her there. How did other reverts handle dress, seating, and explaining the ceremony to family?', 'Maryam S.'],
  ['newlywed', 'Your first real disagreement — what was it actually about?', 'Not the dramatic stuff — ours was about how to load a dishwasher, and it was really about feeling unheard. What was your first one really about?', 'Danish A.'],
  ['newlywed', 'Splitting Eid between two families — what is fair?', 'Both families expect the full day. Couples who survived the rota wars: what system ended the annual negotiation?', 'Fatima Z.'],
  ['newlywed', 'Setting up a first home without going into debt', 'Deposit, furniture, kitchen basics — the list ate our savings plan. What did you buy first, what waited, and what do you wish you had never bought?', 'Jafar S.'],
  ['newlywed', 'One of us loves the mosque, the other prays at home', 'Different rhythms, same deen — but it causes friction about evenings and weekends. Couples with different practice styles: how do you honour both?', 'Shazia A.'],
  ['newlywed', 'Keeping your own friendships after marriage', 'My friends say I vanished; his say the same. How do couples keep real friendships alive without it becoming a loyalty contest?', 'Sakina R.'],
];

// ── Generic warm replies (fit most threads) ──
$REPLIES = [
  'JazakAllah for sharing this — really needed to read something like this today.',
  'This is such an important question. Following for the wisdom in the replies.',
  'We went through exactly this last year. Happy to share what worked for us if helpful.',
  'BarakAllahu feeki for raising this. The adab in the replies here is beautiful.',
  'Saving this thread. The practical advice here is better than most articles.',
  'May Allah bless your search and grant you what is best, even if it is not what you expect.',
  'This deserves more attention. Bumping so more families see it.',
  'Honest question and honest replies — this is what community is for.',
  'We made the opposite choice and it worked out too. There is rarely one right answer.',
  'Please involve your wali early in this. It protects everyone, especially the sisters.',
  'The part about family involvement really resonates. That is where barakah comes from.',
  'As someone on the other side of this now, I promise it gets clearer with time.',
  'Dua for you. And remember: istikhara is about facilitation, not dreams.',
  'This is why I love this community — real questions, no judgment.',
  'We asked our alim the same thing. His answer surprised us — worth asking yours too.',
  'Practical tip from our experience: write down your non-negotiables before emotions get involved.',
  'May Allah put khair in your efforts. The search itself is an act of worship with the right niyyah.',
  'Following. We are in the same boat and the solidarity here helps more than you know.',
  'Beautifully put. Sharing this with my family WhatsApp group.',
  'The cultural vs religious distinction in the replies is so important. Know the difference.',
  'We learned this the hard way — document everything agreed before nikah, kindly but clearly.',
  'This thread is gold. New members should read this before posting their first question.',
  'Patience and prayer. What is written for you will not miss you.',
  'As a parent, I appreciate young people asking these questions openly.',
  'The respect in this discussion is exactly what our community needs more of.',
  'We did this differently in our family and both approaches can work — context matters.',
  'Dua accepted in advance — may your family find ease in this matter.',
  'This is the conversation every family needs but few have openly. Thank you.',
  'Pro tip: keep notes after every meeting. Details blur after the third family.',
  'Allahumma barik. May He bless your home with sakinah.',
  'The financial honesty in these replies is refreshing. More of this please.',
  'We involved both grandmothers and it changed the whole dynamic — for the better.',
  'Remember that the other family is probably just as nervous as you are.',
  'This is such a balanced take. Extremes in either direction cause the problems.',
  'If it helps anyone: we set a 6-month review point and it removed so much pressure.',
  'The dua suggestions here are wonderful. Adding them to my nightly routine.',
  'As a revert, threads like this make me feel less alone. Thank you all.',
  'Clear communication early prevents 90% of the problems described here.',
  'We asked three different scholars and got three nuanced answers — scholarship is not monolithic.',
  'May Allah reward everyone sharing their experience here. This is sadaqah.',
  'Bumping this — every new member should see this discussion.',
  'The kindness in this thread is the best dawah for our community.',
  'We kept it simple and have zero regrets. The marriage is the point, not the event.',
  'Document, document, document — especially mehr and conditions. Kindly, but in writing.',
  'This question comes up every few months and the answers keep getting better.',
  'Sending duas your way. The right match is worth the wait, truly.',
  'Our alim said something I will never forget: marry the deen, the rest follows.',
  'Practical and heartfelt — exactly the mix these discussions need.',
  'We navigated this as a family and came out closer. Hard conversations are worth it.',
  'For anyone anxious reading this: most families figure it out. You will too.',
  'The generational perspective here is valuable — elders, please keep sharing.',
  'This is why verification matters. Trust, but verify — with adab.',
  'Beautiful question. May Allah guide you to what is khair.',
  'We tried the WhatsApp group route and it was chaos. Structured platforms exist for a reason.',
  'The emphasis on wali involvement here is spot on. It is protection, not control.',
  'Reading this as a young person — thank you to the parents sharing so honestly.',
  'Duas for your family. And remember to make dua for others too — it comes back.',
  'This thread answered questions I did not know I had.',
  'The balance between deen and dunya in these replies is exactly right.',
  'We set expectations in writing before the engagement and it saved us twice.',
  'May Allah bless every sincere seeker here with a righteous spouse.',
  'Honest, practical, kind — the three things every rishta discussion needs.',
  'Following for my sister who is searching. This community is a gift.',
  'The scholars-differ point cannot be overstated. Get a ruling from YOUR marja.',
  'We learned to ask about conflict style early. Everything else follows from that.',
  'BarakAllahu feek — this is the kind of post that makes community real.',
  'Patience, prayer, and practical steps. All three, not just one.',
  'This helped me reframe the whole search. JazakAllah khair.',
  'As someone married 10 years: the small kindnesses matter more than the big gestures.',
  'The financial transparency advice here is worth its weight in gold.',
  'We involved a neutral elder as mediator and it changed everything.',
  'Dua, effort, tawakkul — in that order, repeated daily.',
  'This is the most useful thread I have read here in weeks.',
  'May Allah make your path easy and your match righteous.',
  'The cultural pressure described here is real. Hold your boundaries with love.',
  'We chose character over checklist and never looked back.',
  'Beautiful adab in this discussion. This is our community at its best.',
  'For the reverts reading: you belong here fully. Never doubt that.',
  'The practical steps here are actionable today, not someday.',
  'We prayed istikhara and the path opened in ways we could not have planned.',
  'This deserves to be pinned. Mods, please consider it.',
  'The honesty about money is so needed. Debt poisons marriages.',
  'We kept families involved from day one and it made everything easier.',
  'Duas for all the searchers here — may this be the year.',
  'The distinction between needs and wants saved our search. Write both lists.',
  'As a mother, I wept reading some of these replies. Thank you.',
  'This community gives me hope for the next generation, wallahi.',
  'Practical tip: meet in person as early as halal-ly possible. Video hides things.',
  'The marja question comes up constantly — when in doubt, ask your alim directly.',
  'We found that shared values beat shared backgrounds every time.',
  'May Allah bless this platform and everyone building it.',
  'The patience in these replies is a lesson in itself.',
  'We said no to three good proposals before saying yes. Trust the process.',
  'This thread is why I check this community every morning.',
  'Beautifully said. The niyyah behind the search matters enormously.',
  'For anyone new: lurk for a week, then introduce yourself. You will be welcomed.',
  'The follow-up etiquette question is so real. One kind message, then leave it with Allah.',
  'We printed this thread for our family discussion night. JazakAllah to everyone sharing.',
  'Three years into our marriage and still learning from threads like this.',
  'The honesty here about money and expectations — this is what new couples need to read.',
  'Ask your marja\'s office directly for the fiqh side; the community side you will find here.',
  'We kept a shared notebook for decisions like this. Sounds small, changed a lot.',
  'For the parents reading quietly: your duas are doing more than you know.',
  'This is exactly the question I was afraid to ask. Thank you for asking it first.',
  'Location matters less than the support system around the couple. We learned that late.',
  'Document the agreement, keep the tone kind, and involve an elder both sides trust.',
  'Reading this from a different city and the experience is identical. We are one community.',
  'The first year teaches you these things; threads like this teach them cheaper.',
  'Please update us when it resolves — the follow-ups here help the next family.',
  'We disagreed with our families on this and stayed respectful. Both can be true.',
  'A short istikhara, a clear list of non-negotiables, and tawakkul. That is the formula that worked for us.',
  'The revert perspectives in this community are a treasure. Please keep posting.',
  'We budgeted this on paper before the nikah and it removed half the stress.',
  'Someone should pin this for the new members joining every week.',
  'Kindness in the replies is why people dare to ask real questions here.',
  'We chose the simpler option and our families thanked us later.',
];

// ── Seeder logic ───────────────────────────────────────────────
function communityUuid(): string
{
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}

try {
    require_once __DIR__ . '/lib/db.php';
} catch (Throwable $e) {
    // lib/db.php already loaded by cron trigger in some setups
}

$db = db();

// Track used content so nothing repeats within a cycle. The log also
// remembers which room each item was last seeded into, so a later cycle
// can re-use the item in a DIFFERENT room (see the cycle branch below).
$db->exec("CREATE TABLE IF NOT EXISTS community_seed_log (
  content_key VARCHAR(64) NOT NULL PRIMARY KEY,
  used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if ($db->query("SHOW COLUMNS FROM community_seed_log LIKE 'room'")->fetchColumn() === false) {
    $db->exec("ALTER TABLE community_seed_log ADD COLUMN room VARCHAR(32) NULL");
}

$used = [];
$lastRoom = [];
foreach ($db->query('SELECT content_key, room FROM community_seed_log')->fetchAll() as $r) {
    $used[$r['content_key']] = true;
    $lastRoom[$r['content_key']] = $r['room'];
}

// Pick 2 unused posts. When every catalogue item has been used, the pool
// CYCLES instead of going silent: the used log resets and items are
// re-used, each in a different room than its last use wherever a room
// without a live copy of the title exists, so the D-03 same-room
// duplicate guard below is not tripped by the cycle itself. (The old
// never-recycle rule returned ok:true while inserting nothing for a
// month — Nov–Dec 2026 — while the workflow reported success daily.)
// With one post left in a cycle, seed just that one; the next run cycles.
$available = [];
foreach ($COMMUNITY_POSTS as $i => $p) {
    $key = 'post-' . md5($p[1]);
    if (!isset($used[$key])) $available[] = [$i, $key];
}
$cycled = false;
if (count($available) === 0) {
    $cycled = true;
    $db->exec('DELETE FROM community_seed_log');
    $used = [];
    foreach ($COMMUNITY_POSTS as $i => $p) {
        $available[] = [$i, 'post-' . md5($p[1])];
    }
    echo "NOTE: seed pool exhausted — new cycle started; catalogue items will be re-used in different rooms than their last use\n";
}
shuffle($available);
$chosen = array_slice($available, 0, 2);

$insPost = $db->prepare('INSERT INTO posts (id, community_id, author_id, author_name, title, body, likes) VALUES (?, ?, NULL, ?, ?, ?, ?)');
$insRoom = $db->prepare("INSERT IGNORE INTO communities (id, name) VALUES (?, ?)");
// 'all' is a client-side pseudo-room (every room's feed), never a DB row.
$ROOM_NAMES = ['hyderabad' => 'Hyderabad', 'dubai' => 'Dubai', 'dallas' => 'Dallas', 'london' => 'London', 'toronto' => 'Toronto', 'reverts' => 'Reverts', 'parents' => 'Parents', 'newlywed' => 'Newlywed', 'general' => 'General'];
$insReply = $db->prepare('INSERT INTO replies (id, post_id, author_id, author_name, body) VALUES (?, ?, NULL, ?, ?)');
$insLog = $db->prepare('INSERT IGNORE INTO community_seed_log (content_key, room) VALUES (?, ?)');
// Rooms a cycled item may rotate into ('all' is a client-side
// pseudo-room, never a rotation target).
$ROTATION_ROOMS = ['general', 'hyderabad', 'dubai', 'dallas', 'london', 'toronto', 'reverts', 'parents', 'newlywed'];
// D-03 guard: a catalogue post may be inserted only if no LIVE copy of the
// same title already exists in the same room.
$existsPost = $db->prepare('SELECT 1 FROM posts WHERE community_id = ? AND title = ? AND is_hidden = 0 LIMIT 1');

$postsMade = 0;
$repliesMade = 0;
$postsSkipped = 0;

foreach ($chosen as [$i, $key]) {
    [$community, $title, $body, $author] = $COMMUNITY_POSTS[$i];
    $targetRoom = $community;
    if ($cycled) {
        // Re-use this item in a different room than its last use: try the
        // catalogue room first when it differs from the last-used room,
        // then the rotation rooms; take the first room with no live copy
        // of this title. If every room already has a live copy, log the
        // pick under its previous room (so the next cycle still rotates
        // it) and move on.
        $prevRoom = $lastRoom[$key] ?? $community;
        $candidates = [];
        if ($community !== $prevRoom) $candidates[] = $community;
        foreach ($ROTATION_ROOMS as $r) {
            if ($r !== $prevRoom && !in_array($r, $candidates, true)) $candidates[] = $r;
        }
        $targetRoom = null;
        foreach ($candidates as $cand) {
            $existsPost->execute([$cand, $title]);
            $taken = $existsPost->fetchColumn() !== false;
            $existsPost->closeCursor();
            if (!$taken) { $targetRoom = $cand; break; }
        }
        if ($targetRoom === null) {
            $insLog->execute([$key, $prevRoom]);
            $postsSkipped++;
            continue;
        }
    }
    // Never insert a second live copy of a catalogue post in the same
    // room (D-03). The pick is still logged below so the rotation
    // advances past it.
    $existsPost->execute([$targetRoom, $title]);
    $alreadyLive = $existsPost->fetchColumn() !== false;
    $existsPost->closeCursor();
    if ($alreadyLive) {
        $insLog->execute([$key, $targetRoom]);
        $postsSkipped++;
        continue;
    }
    // Never orphan a post in a room that doesn't exist (the /community/dallas
    // 404: rooms only resolve from the DB `communities` table in remote mode).
    if ($targetRoom !== 'all' && isset($ROOM_NAMES[$targetRoom])) {
        $insRoom->execute([$targetRoom, $ROOM_NAMES[$targetRoom]]);
    }
    $postId = communityUuid();
    $likes = mt_rand(3, 28);
    $insPost->execute([$postId, $targetRoom, $author, $title, $body, $likes]);
    $insLog->execute([$key, $targetRoom]);
    $postsMade++;

    // 2-4 replies per post, varied authors (never the post author twice in a row)
    $n = mt_rand(2, 4);
    $replyPool = $REPLIES;
    shuffle($replyPool);
    $lastAuthor = $author;
    for ($k = 0; $k < $n; $k++) {
        $rAuthor = $AUTHORS[array_rand($AUTHORS)];
        if ($rAuthor === $lastAuthor) $rAuthor = 'Anonymous';
        $lastAuthor = $rAuthor;
        $insReply->execute([communityUuid(), $postId, $rAuthor, $replyPool[$k]]);
        $repliesMade++;
    }
}

echo "OK: seeded $postsMade posts, $repliesMade replies"
    . ($postsSkipped > 0 ? ", $postsSkipped skipped (already live)" : '')
    . ($cycled ? ' [new cycle]' : '')
    . "\n";
