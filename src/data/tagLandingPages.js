// Programmatic SEO landing pages — 11 tag phrases × every profile city/country.
// Each tag type has a distinct content angle; each place injects its own
// context (city vs country, region). Generated pages merge with the
// hand-written LANDING_PAGES (hand-written wins on slug conflicts).
//
// The 11 tags (from Syed's "Popular searches" spec):
//   Shia Rishta in {place}, Shia Rishtay in {place}, Shia Nikah in {place},
//   Shia Marriage in {place}, Shia Matrimony in {place}, {place} Shia Brides,
//   {place} Shia Grooms, Shia Shaadi in {place}, Find Shia Rishta {place},
//   {place} Shia Matrimonial, Shia Nikah Match {place}

import { inPlace } from './placeGrammar.js';

// ── Places: every city + country present in member profiles ────────────────
export const TAG_PLACES = [
  // Cities
  { slug: 'karachi', name: 'Karachi', type: 'city', country: 'Pakistan', region: 'South Asia' },
  { slug: 'lahore', name: 'Lahore', type: 'city', country: 'Pakistan', region: 'South Asia' },
  { slug: 'sargodha', name: 'Sargodha', type: 'city', country: 'Pakistan', region: 'South Asia' },
  { slug: 'mumbai', name: 'Mumbai', type: 'city', country: 'India', region: 'South Asia' },
  { slug: 'chennai', name: 'Chennai', type: 'city', country: 'India', region: 'South Asia' },
  { slug: 'bangalore', name: 'Bangalore', type: 'city', country: 'India', region: 'South Asia' },
  { slug: 'dubai', name: 'Dubai', type: 'city', country: 'UAE', region: 'the Gulf' },
  { slug: 'abu-dhabi', name: 'Abu Dhabi', type: 'city', country: 'UAE', region: 'the Gulf' },
  { slug: 'toronto', name: 'Toronto', type: 'city', country: 'Canada', region: 'North America' },
  { slug: 'london', name: 'London', type: 'city', country: 'the United Kingdom', region: 'Europe' },
  { slug: 'chicago', name: 'Chicago', type: 'city', country: 'the USA', region: 'North America' },
  { slug: 'houston', name: 'Houston', type: 'city', country: 'the USA', region: 'North America' },
  { slug: 'washington-dc', name: 'Washington DC', type: 'city', country: 'the USA', region: 'North America' },
  { slug: 'silver-spring', name: 'Silver Spring', type: 'city', country: 'the USA', region: 'North America' },
  { slug: 'sydney', name: 'Sydney', type: 'city', country: 'Australia', region: 'Oceania' },
  // Countries
  { slug: 'pakistan', name: 'Pakistan', type: 'country', region: 'South Asia' },
  { slug: 'india', name: 'India', type: 'country', region: 'South Asia' },
  { slug: 'uae', name: 'UAE', type: 'country', region: 'the Gulf' },
  { slug: 'canada', name: 'Canada', type: 'country', region: 'North America' },
  { slug: 'usa', name: 'USA', type: 'country', region: 'North America' },
  { slug: 'united-kingdom', name: 'United Kingdom', type: 'country', region: 'Europe' },
  { slug: 'australia', name: 'Australia', type: 'country', region: 'Oceania' },
];

// ── The 11 tag templates ───────────────────────────────────────────────────
// Each has: slug pattern, title/h1 builders, and a distinct content angle.
const TAG_DEFS = [
  {
    id: 'rishta',
    slug: p => `shia-rishta-${p.slug}`,
    phrase: p => `Shia Rishta ${inPhrase(p)}`,
    h1: p => `Shia Rishta ${inPhrase(p)}`,
    title: p => `Shia Rishta ${inPhrase(p)} | Find Shia Profiles – Shia Rishta`,
    desc: p => `Find a Shia rishta ${inPhrase(p)}. Profiles, wali-involved introductions, and photo privacy — the nikah-first platform. Join free.`,
    angle: 'search',
  },
  {
    id: 'rishtay',
    slug: p => `shia-rishtay-${p.slug}`,
    phrase: p => `Shia Rishtay ${inPhrase(p)}`,
    h1: p => `Shia Rishtay ${inPhrase(p)}`,
    title: p => `Shia Rishtay ${inPhrase(p)} | Shia Rishta Profiles – Shia Rishta`,
    desc: p => `Shia rishtay ${inPhrase(p)} — browse Shia profiles seeking nikah, with family involvement from the start. Free to join.`,
    angle: 'search-urdu',
  },
  {
    id: 'nikah',
    slug: p => `shia-nikah-${p.slug}`,
    phrase: p => `Shia Nikah ${inPhrase(p)}`,
    h1: p => `Shia Nikah ${inPhrase(p)}`,
    title: p => `Shia Nikah ${inPhrase(p)} | Nikah-First Matchmaking – Shia Rishta`,
    desc: p => `Seeking nikah ${inPhrase(p)}? Meet Shia singles on a nikah-first platform — no casual dating, just serious marriage intent. Join free.`,
    angle: 'nikah',
  },
  {
    id: 'marriage',
    slug: p => `shia-marriage-${p.slug}`,
    phrase: p => `Shia Marriage ${inPhrase(p)}`,
    h1: p => `Shia Marriage ${inPhrase(p)}`,
    title: p => `Shia Marriage ${inPhrase(p)} | Find Your Life Partner – Shia Rishta`,
    desc: p => `Shia marriage ${inPhrase(p)} starts with the right introduction. Profiles, family involvement, and privacy-first matchmaking. Join free.`,
    angle: 'marriage',
  },
  {
    id: 'matrimony',
    slug: p => `shia-matrimony-${p.slug}`,
    phrase: p => `Shia Matrimony ${inPhrase(p)}`,
    h1: p => `Shia Matrimony ${inPhrase(p)}`,
    title: p => `Shia Matrimony ${inPhrase(p)} | Trusted Matchmaking – Shia Rishta`,
    desc: p => `Shia matrimony ${inPhrase(p)} — a trusted platform with profiles, marja-aware filters, and wali workflows. Join free.`,
    angle: 'matrimony',
  },
  {
    id: 'brides',
    slug: p => `${p.slug}-shia-brides`,
    phrase: p => `${p.name} Shia Brides`,
    h1: p => `${p.name} Shia Brides`,
    title: p => `${p.name} Shia Brides | Profiles Seeking Nikah – Shia Rishta`,
    desc: p => `Meet ${p.name} Shia brides seeking nikah. Profiles, photo privacy she controls, and wali-involved introductions. Browse free.`,
    angle: 'brides',
  },
  {
    id: 'grooms',
    slug: p => `${p.slug}-shia-grooms`,
    phrase: p => `${p.name} Shia Grooms`,
    h1: p => `${p.name} Shia Grooms`,
    title: p => `${p.name} Shia Grooms | Profiles Seeking Nikah – Shia Rishta`,
    desc: p => `Meet ${p.name} Shia grooms seeking nikah. Profiles, clear intentions, and family-to-family introductions. Browse free.`,
    angle: 'grooms',
  },
  {
    id: 'shaadi',
    slug: p => `shia-shaadi-${p.slug}`,
    phrase: p => `Shia Shaadi ${inPhrase(p)}`,
    h1: p => `Shia Shaadi ${inPhrase(p)}`,
    title: p => `Shia Shaadi ${inPhrase(p)} | Find Your Match – Shia Rishta`,
    desc: p => `Shia shaadi ${inPhrase(p)} — find a compatible match with profiles and family involvement. The modern way to arrange a blessed shaadi. Join free.`,
    angle: 'shaadi',
  },
  {
    id: 'find',
    slug: p => `find-shia-rishta-${p.slug}`,
    phrase: p => `Find Shia Rishta ${p.name}`,
    h1: p => `Find Shia Rishta ${inPhrase(p)}`,
    title: p => `Find Shia Rishta ${inPhrase(p)} | Start Today – Shia Rishta`,
    desc: p => `Find a Shia rishta ${inPhrase(p)} today. Create a free profile, browse matches, and involve your family from day one.`,
    angle: 'find',
  },
  {
    id: 'matrimonial',
    slug: p => `${p.slug}-shia-matrimonial`,
    phrase: p => `${p.name} Shia Matrimonial`,
    h1: p => `${p.name} Shia Matrimonial`,
    title: p => `${p.name} Shia Matrimonial | Profiles & Matchmaking – Shia Rishta`,
    desc: p => `${p.name} Shia matrimonial — profiles, matchmaking, and wali workflows built for Shia families seeking nikah. Free to join.`,
    angle: 'matrimonial',
  },
  {
    id: 'nikah-match',
    slug: p => `shia-nikah-match-${p.slug}`,
    phrase: p => `Shia Nikah Match ${p.name}`,
    h1: p => `Shia Nikah Match ${inPhrase(p)}`,
    title: p => `Shia Nikah Match ${inPhrase(p)} | Compatible Matches – Shia Rishta`,
    desc: p => `Your Shia nikah match ${inPhrase(p)} — compatibility on marja, practice, and family values, not just photos. Find your match free.`,
    angle: 'match',
  },
  {
    id: 'shia-match',
    slug: p => `shia-match-${p.slug}`,
    phrase: p => `Shia Match ${p.name}`,
    h1: p => `Shia Match ${inPhrase(p)}`,
    title: p => `Shia Match ${inPhrase(p)} | Find Your Shia Match – Shia Rishta`,
    desc: p => `Find your Shia match ${inPhrase(p)}. Shia singles seeking nikah, matched on deen and values. Join free and meet your match.`,
    angle: 'shia-match',
  },
];

// ── Content builders: distinct angle per tag type ──────────────────────────
function inPhrase(place) {
  // Country names that take the article ("in the USA", "in the UAE") are
  // handled by placeGrammar.js (2026-11-24 audit E-03) — this used to
  // interpolate the bare name for both branches, producing "in USA".
  return inPlace(place.name);
}
function inContext(place) {
  // "your family is in Karachi, Pakistan" / "your family is in the USA":
  // the city form keeps its country suffix, the country form takes the
  // article where grammar requires it.
  return place.type === 'city' ? `in ${place.name}, ${place.country}` : inPlace(place.name);
}
function placeContext(place) {
  if (place.type === 'city') return `${place.name}, ${place.country}`;
  return place.name;
}

const ANGLES = {
  'search': {
    intro: p => [
      `Searching for a Shia rishta ${inPhrase(p)} means looking in the right place. Shia Rishta is the nikah-first platform where every profile is Shia — filter by marja, sect, practice, and family values to find genuinely compatible matches ${inPhrase(p)}.`,
      `Whether your family is ${inContext(p)} or you're searching from elsewhere for someone there, the platform keeps the process dignified: profiles, photo privacy you control, and your wali involved from the first introduction.`,
    ],
    sections: p => [
      { h2: `Why search ${inPhrase(p)} on Shia Rishta`, body: [`Generic matrimonial sites treat "Muslim" as one checkbox. But a Shia family ${inPhrase(p)} needs marja compatibility, Muharram observance alignment, and family structures built around nikah — filters Shia Rishta was designed around from day one.`] },
      { h2: 'How it works', body: [`Create a free profile with honest detail about your practice and expectations. Browse profiles ${inPhrase(p)}, express interest where there is genuine alignment, and bring your wali in early — the strongest matches are the ones where families were involved from the start.`] },
    ],
    faqs: p => [
      { q: `Is Shia Rishta free ${inPhrase(p)}?`, a: 'Yes. Joining, creating a profile, browsing, messaging, and verification are all free — everywhere.' },
      { q: `How do I know profiles ${inPhrase(p)} are genuine?`, a: 'Profiles go through identity and marriage-intention checks, and photo privacy tiers mean members reveal themselves gradually to serious prospects only.' },
    ],
  },
  'search-urdu': {
    intro: p => [
      `Ap ${placeContext(p)} mein Shia rishtay talash kar rahe hain? Shia Rishta par har profile Shia hai — marja, maslak, aur deeni mizaaj ke hisaab se filter karein aur ${inPhrase(p)} apne liye munasib rishta payein.`,
      `Searching for Shia rishtay ${inPhrase(p)} works best on a platform built for it: profiles, family involvement from the start, and complete photo privacy — join free and begin today.`,
    ],
    sections: p => [
      { h2: `Rishtay ${inPhrase(p)} — with dignity`, body: [`Rishta hunting through relatives and WhatsApp forwards ${inPhrase(p)} is exhausting and often fruitless. Shia Rishta brings the process online without losing what matters: wali involvement, family-to-family communication, and profiles created with nikah as the stated purpose.`] },
      { h2: 'Shuruwat kaise karein', body: [`Muft profile banayein, apni deeni aur khandani tawakkoat saaf likhein, ${inPhrase(p)} profiles dekhein, aur jahan dil mile wahan izzat se rabta karein. Wali ko shuru se shamil rakhein — yahi tareeqa sab se kamyab hai.`] },
    ],
    faqs: p => [
      { q: `Kya Shia Rishta ${inPhrase(p)} muft hai?`, a: 'Jee haan. Profile, browsing, messaging aur verification — sab kuch muft hai.' },
      { q: `Are profiles ${inPhrase(p)} verified?`, a: 'Verification is optional. Members can earn an ID-verified badge (government ID) or a Photo-verified badge (selfie).' },
    ],
  },
  'nikah': {
    intro: p => [
      `If your goal is nikah ${inPhrase(p)} — not dating, not "seeing where it goes" — you need a platform where everyone else wants the same thing. Shia Rishta is nikah-first: every profile states marriage intent, and the process is built around families, not swipes.`,
      `Members ${inPhrase(p)} use Shia Rishta to find a spouse with compatible deen, marja, and family values — then involve both families early, the way nikah is meant to happen.`,
    ],
    sections: p => [
      { h2: `Nikah-first, ${inPhrase(p)}`, body: [`Casual dating apps waste the time of people seeking nikah. Here, intention is stated upfront: profiles describe practice, family expectations, and timeline honestly, so conversations ${inPhrase(p)} start from seriousness, not small talk.`] },
      { h2: 'From introduction to nikah', body: [`Express interest, talk with mutual respect, involve your wali early, and let families meet when both sides are serious. The platform supports each step — private messaging, guardian approvals, and family-to-family communication — until nikah.`] },
    ],
    faqs: p => [
      { q: `Is this only for people seeking nikah ${inPhrase(p)}?`, a: 'Yes. Every profile is created with marriage as its stated purpose — there is no casual dating on the platform.' },
      { q: 'How long does the process take?', a: 'It varies, but members who involve their families early and state expectations clearly tend to find serious matches fastest.' },
    ],
  },
  'marriage': {
    intro: p => [
      `A Shia marriage ${inPhrase(p)} begins long before the nikah khutbah — it begins with finding the right person. Shia Rishta helps you find a spouse ${inPhrase(p)} whose deen, marja, and family values align with yours, so the marriage starts on solid ground.`,
      `Browse profiles ${inPhrase(p)}, filter by what actually decides compatibility, and build the relationship with family involvement from the start — because the strongest marriages are family-supported marriages.`,
    ],
    sections: p => [
      { h2: `What makes a strong Shia marriage ${inPhrase(p)}`, body: [`Shared marja, compatible practice, aligned family expectations, and honest communication. Shia Rishta filters on exactly these — so you meet people ${inPhrase(p)} with whom a lasting marriage is actually plausible, not just a pleasant conversation.`] },
      { h2: 'Build it right', body: [`Start with a complete, honest profile. Look for the same in others. Involve your wali early. Meet families before feelings outrun judgment. The platform is designed around this sequence because it works.`] },
    ],
    faqs: p => [
      { q: `Can I find a marriage partner ${inPhrase(p)} here?`, a: 'Yes — that is the platform\u2019s entire purpose. Every member is seeking marriage.' },
      { q: 'Do families get involved?', a: 'They should, and the platform makes it easy: wali connections, guardian approvals, and family-to-family messaging are built in.' },
    ],
  },
  'matrimony': {
    intro: p => [
      `Shia matrimony ${inPhrase(p)} deserves better than generic "Muslim matrimonial" sites that don't understand marja, sect, or Muharram. Shia Rishta is the matrimony platform built exclusively for Shia families — with the filters, privacy, and wali workflows that Shia matchmaking actually requires.`,
      `Members ${inPhrase(p)} create detailed matrimonial profiles covering deen, education, family background, and expectations — then connect through a process their families can trust.`,
    ],
    sections: p => [
      { h2: `Matrimony ${inPhrase(p)}, done properly`, body: [`A proper Shia matrimonial process ${inPhrase(p)} means: ID-verified badges available, marja-aware matching, photo privacy the member controls, and wali involvement from the first introduction. Shia Rishta implements all four — free.`] },
      { h2: 'For parents and guardians', body: [`If you are a parent searching ${inPhrase(p)} for your son or daughter: create a guardian-linked profile, review introductions together, and communicate family-to-family. The platform respects the traditional process while making it vastly more efficient.`] },
    ],
    faqs: p => [
      { q: `Is this a Shia-only matrimony service ${inPhrase(p)}?`, a: 'Yes. Every profile on the platform is Shia — that is the founding premise.' },
      { q: 'What does it cost?', a: 'Nothing. Joining, profiles, browsing, messaging, and verification are free.' },
    ],
  },
  'brides': {
    intro: p => [
      `Searching for a Shia bride ${inPhrase(p)}? Meet Shia women seriously seeking nikah — with profiles that show deen, education, family values, and expectations honestly, so you can shortlist with confidence.`,
      `Every bride ${inPhrase(p)} controls her photo privacy, her wali can be involved from the first introduction, and conversations begin only on mutual interest — dignity for her, clarity for you.`,
    ],
    sections: p => [
      { h2: `What to look for in ${placeContext(p)}`, body: [`Beyond the profile, look for consistency: does her description of practice match her daily life? Is her family involved early? Are expectations stated clearly? The clearest profiles ${inPhrase(p)} — honest about deen, family, and hopes — lead to the most serious conversations.`] },
      { h2: 'Approach with respect', body: [`Bring your own clarity: a complete profile from the groom\u2019s side, with family details and wali readiness, is what serious brides ${inPhrase(p)} and their families respond to first. Express interest, wait for mutuality, then let families talk.`] },
    ],
    faqs: p => [
      { q: `Are brides ${inPhrase(p)} verified?`, a: 'Verification is optional. A bride can earn an ID-verified badge (government ID) or a Photo-verified badge (selfie).' },
      { q: 'Who sees her photos?', a: 'She decides: everyone, only after mutual interest, or only after matching — changeable at any time.' },
    ],
  },
  'grooms': {
    intro: p => [
      `Searching for a Shia groom ${inPhrase(p)}? Meet Shia men seriously seeking nikah — with clear intentions, stated expectations, and family backgrounds you can evaluate properly.`,
      `Grooms ${inPhrase(p)} on Shia Rishta create detailed profiles: practice, profession, family, timeline. Filter by what matters to your family, then begin with a respectful, wali-involved introduction.`,
    ],
    sections: p => [
      { h2: `What to look for in ${placeContext(p)}`, body: [`Look for clarity about deen and practice, a stated timeline, and willingness to involve families early. The most serious grooms ${inPhrase(p)} write complete profiles and welcome wali involvement — evasiveness about either is a signal worth noting.`] },
      { h2: 'How introductions work', body: [`Express interest where there is genuine alignment. When it is mutual, begin talking — and bring your wali in early. Family-to-family communication ${inPhrase(p)} is built into the platform because that is how Shia marriages are properly arranged.`] },
    ],
    faqs: p => [
      { q: `Are grooms ${inPhrase(p)} verified?`, a: 'Verification is optional. A groom can earn an ID-verified badge (government ID) or a Photo-verified badge (selfie).' },
      { q: 'Can my wali review introductions?', a: 'Yes. Connect your wali or guardian to review introductions and approve next steps.' },
    ],
  },
  'shaadi': {
    intro: p => [
      `Planning a Shia shaadi ${inPhrase(p)} starts with finding the right match. Shia Rishta helps families ${inPhrase(p)} find compatible Shia partners — serious about nikah, and ready to involve both families.`,
      `From first introduction to the shaadi itself, the platform keeps the process organized: private messaging, guardian approvals, and family-to-family communication, all in one place.`,
    ],
    sections: p => [
      { h2: `The road to shaadi ${inPhrase(p)}`, body: [`A blessed shaadi ${inPhrase(p)} begins with the right niyyah and the right introduction. Create your profile, search matches, talk with mutual respect, involve families early — and when both sides are certain, plan the nikah with everyone\u2019s duas.`] },
      { h2: 'Why families choose Shia Rishta', body: [`Because it respects the process: no public exposure of your search, photo privacy you control, wali workflows that work across distances, and a community ${inPhrase(p)} that shares your values. Shaadi is a family event — the search for a partner should honor that.`] },
    ],
    faqs: p => [
      { q: `Can our whole family use it for the shaadi search ${inPhrase(p)}?`, a: 'Yes — guardian-linked profiles let parents and walis participate directly in the search and review introductions.' },
      { q: 'Is it free?', a: 'Completely. Profiles, browsing, messaging, and verification cost nothing.' },
    ],
  },
  'find': {
    intro: p => [
      `Ready to find a Shia rishta ${inPhrase(p)}? Start here: create a free profile in minutes, tell us what matters — marja, practice, family values, location — and browse Shia profiles ${inPhrase(p)} seeking nikah.`,
      `No endless scrolling through incompatible profiles. No explaining your marja to people who have never heard of it. Just a focused search ${inPhrase(p)} among people who share your deen and your goal.`,
    ],
    sections: p => [
      { h2: `Your search ${inPhrase(p)}, step by step`, body: [`1. Create your free profile with honest detail. 2. Set filters: location ${inPhrase(p)}, marja, practice, age, education. 3. Browse matches and express interest. 4. Talk, involve your wali, and let families meet. Most members ${inPhrase(p)} find serious conversations within weeks of a complete profile.`] },
      { h2: 'Make your profile work', body: [`Complete profiles get 5× more serious interest: a clear photo (or photo-privacy setting), honest practice description, family background, and stated expectations. Write like you are introducing yourself to a respected elder — because you are.`] },
    ],
    faqs: p => [
      { q: `How fast can I find a rishta ${inPhrase(p)}?`, a: 'Members with complete profiles and early family involvement typically find serious matches within weeks to a few months.' },
      { q: 'What does "verified" mean?', a: 'An ID-verified badge means a member’s government ID was approved by a person; a Photo-verified badge means their selfie was approved. Verification is optional and checks identity, not character.' },
    ],
  },
  'matrimonial': {
    intro: p => [
      `${placeContext(p)} Shia matrimonial — profiles, matchmaking, and marriage services for Shia families, all in one nikah-first platform. ID-verified badges available, marja-aware filters, and wali workflows designed for how Shia marriages actually happen.`,
      `Whether you are the one marrying or a parent searching for your child, the matrimonial process ${inPhrase(p)} is fully supported: detailed profiles, family involvement tools, and privacy controls throughout.`,
    ],
    sections: p => [
      { h2: `Matrimonial services ${inPhrase(p)}`, body: [`Profile creation with Shia-specific fields (marja, sect, practice level). Member directory with ID-verified badges available ${inPhrase(p)}. Interest and introduction system with mutual consent. Wali and guardian participation. Family-to-family messaging. Biodata maker for sharing profiles offline. All free.`] },
      { h2: 'Built for Shia families', body: [`Unlike generic matrimonial sites, every filter, field, and workflow here understands Shia practice — because the platform serves only Shia families ${inPhrase(p)} and everywhere else.`] },
    ],
    faqs: p => [
      { q: `Is this matrimonial service really free ${inPhrase(p)}?`, a: 'Yes — joining, profiles, browsing, messaging, verification, and the biodata maker are all free.' },
      { q: 'Can parents create profiles for their children?', a: 'Yes — guardian-linked profiles are a core feature, with the member\u2019s consent and participation.' },
    ],
  },
  'match': {
    intro: p => [
      `Your Shia nikah match ${inPhrase(p)} is someone compatible on what actually matters: marja, practice, family values, life goals. Shia Rishta matches on compatibility — not just photos — so introductions ${inPhrase(p)} start from genuine alignment.`,
      `Create your profile, set what matters to you, and discover matches ${inPhrase(p)} ranked by real compatibility. Then let the conversation — and your families — take it from there.`,
    ],
    sections: p => [
      { h2: `How matching works ${inPhrase(p)}`, body: [`Compatibility considers marja, sect, practice level, prayer, family involvement preferences, location ${inPhrase(p)}, education, and timeline. The more honest your profile, the better your matches — the system can only work with what you tell it.`] },
      { h2: 'From match to nikah', body: [`A good match ${inPhrase(p)} is the beginning, not the end: talk with respect, verify alignment in conversation, involve your wali early, and bring families together when both sides are serious. The platform guides each step.`] },
    ],
    faqs: p => [
      { q: `How are matches ${inPhrase(p)} ranked?`, a: 'By compatibility across marja, practice, family values, location, and stated expectations — not by photo popularity.' },
      { q: 'What if I don\u2019t find a match immediately?', a: 'New profiles join daily. Keep your profile complete and check back — and consider widening location filters.' },
    ],
  },
  'shia-match': {
    intro: p => [
      `Looking for your Shia match ${inPhrase(p)}? You are in the right place. Shia Rishta connects Shia singles ${inPhrase(p)} who are serious about nikah — profiles, honest intentions, and families involved from the start.`,
      `A true Shia match ${inPhrase(p)} shares more than a city: shared marja, compatible practice, aligned family values. That is what the platform matches on — so every introduction ${inPhrase(p)} has real potential.`,
    ],
    sections: p => [
      { h2: `Find your Shia match ${inPhrase(p)}`, body: [`Start with a free profile that says who you are: your deen, your practice, your family, your hopes. Then browse Shia singles ${inPhrase(p)}, filter by marja and values, and reach out where there is genuine compatibility. Your match ${inPhrase(p)} is here — the platform just makes the introduction dignified.`] },
      { h2: 'Why Shia Rishta for your match', body: [`Because a Shia match needs Shia filters: marja, sect, Muharram observance, wali workflows. Generic platforms cannot do this. Here, every member ${inPhrase(p)} is Shia and seeking nikah — so you never waste time explaining the basics to someone who does not share them.`] },
    ],
    faqs: p => [
      { q: `How do I find my Shia match ${inPhrase(p)}?`, a: 'Create a free profile, set your filters for location, marja, and practice, then browse profiles and express interest where there is alignment.' },
      { q: 'Is finding a match free?', a: 'Yes — profiles, browsing, matching, messaging, and verification are all free.' },
    ],
  },
};

// ── All 11 tags, rendered on every page ("Popular searches") ───────────────
function allTags(place) {
  return TAG_DEFS.map(t => ({ label: t.phrase(place), to: `/${t.slug(place)}` }));
}

/**
 * Title length fit (2026-11-24 audit, Phase 8 / Track C title trims).
 *
 * SERPs truncate titles around 60 characters. The templates above compose
 * "<phrase> | <benefit> – Shia Rishta", which overflows for long place
 * names (the United Kingdom, Silver Spring, Washington DC…). Rather than
 * shortening every title — most fit — an over-length title is reduced
 * deterministically, keywords first:
 *   1. If the phrase already carries the brand ("Shia Rishta in …",
 *      "Find Shia Rishta in …"), drop the trailing " – Shia Rishta".
 *   2. Otherwise drop the middle benefit segment, keeping
 *      "<phrase> – Shia Rishta".
 *   3. If it still overflows, drop the trailing brand as well.
 * Titles at or under the limit are returned untouched, so this changes
 * only the pages the audit flagged.
 */
const TITLE_MAX = 60;
function fitTitle(title) {
  if (title.length <= TITLE_MAX) return title;
  const SUFFIX = ' – Shia Rishta';
  let t = title;
  if (t.endsWith(SUFFIX) && t.slice(0, -SUFFIX.length).includes('Shia Rishta')) {
    t = t.slice(0, -SUFFIX.length);
  }
  if (t.length > TITLE_MAX && t.includes(' | ')) {
    t = t.split(' | ')[0] + (title.endsWith(SUFFIX) ? SUFFIX : '');
  }
  if (t.length > TITLE_MAX && t.endsWith(SUFFIX)) {
    t = t.slice(0, -SUFFIX.length);
  }
  return t;
}

// ── Page builder ───────────────────────────────────────────────────────────
function buildPage(tag, place) {
  const angle = ANGLES[tag.angle];
  const tags = allTags(place);
  // Related: other tag variants for the same place + same tag in other places
  const related = [
    ...TAG_DEFS.filter(t => t.id !== tag.id).slice(0, 4).map(t => ({
      to: `/${t.slug(place)}`,
      label: t.phrase(place),
    })),
    ...TAG_PLACES.filter(p => p.slug !== place.slug).slice(0, 3).map(p => ({
      to: `/${tag.slug(p)}`,
      label: tag.phrase(p),
    })),
  ];
  return {
    title: fitTitle(tag.title(place)),
    desc: tag.desc(place),
    h1: tag.h1(place),
    breadcrumb: tag.phrase(place),
    intro: angle.intro(place),
    sections: angle.sections(place),
    faqs: angle.faqs(place),
    related,
    popularTags: tags,
  };
}

// ── Public API ─────────────────────────────────────────────────────────────
// slug → page data. Hand-written LANDING_PAGES entries take precedence
// (merged at the LandingPage component level).
export function buildTagLandingPages() {
  const pages = {};
  for (const place of TAG_PLACES) {
    for (const tag of TAG_DEFS) {
      const slug = tag.slug(place);
      pages[slug] = buildPage(tag, place);
    }
  }
  return pages;
}

export function tagLandingSlugs() {
  const slugs = [];
  for (const place of TAG_PLACES) {
    for (const tag of TAG_DEFS) {
      slugs.push(tag.slug(place));
    }
  }
  return slugs;
}

// ── Internal-link helpers (2026-10-24, indexing fix) ────────────────────────
// Tag pages were sitemap-only orphans: nothing on the site linked to them, so
// Google crawled them slowly or not at all. These helpers let city pages,
// the /locations hub, and the prerender script link to tag pages from a
// single source of truth (TAG_DEFS) — no duplicated slug patterns to drift.
// Returns null when the place has no tag pages (most cities), so callers can
// fall back to plain text instead of linking to a 404.
export function tagPagesForPlace(placeSlug) {
  const place = TAG_PLACES.find(p => p.slug === placeSlug);
  if (!place) return null;
  return TAG_DEFS.map(t => ({ slug: t.slug(place), phrase: t.phrase(place) }));
}

// Reverse map: given a tag-page slug, find its place + tag. Null when the
// slug is not a generated tag page (e.g. a hand-written landing page).
export function placeForTagSlug(tagSlug) {
  for (const place of TAG_PLACES) {
    for (const tag of TAG_DEFS) {
      if (tag.slug(place) === tagSlug) return { place, tag };
    }
  }
  return null;
}

export const TAG_LANDING_COUNT = TAG_PLACES.length * TAG_DEFS.length;

// ── Prerender SEO: same shape as landingRouteSeo() output ───────────────────
// Used by scripts/prerender-routes.mjs so every generated page gets a unique
// title, description, H1, and body copy in its static HTML.
export function tagLandingSeo(liveCounts = null) {
  const pages = buildTagLandingPages();
  const out = {};
  for (const [slug, page] of Object.entries(pages)) {
    const sections = [
      ...page.intro.slice(1).map(p => ({ h2: page.h1, p: [p] })),
      ...page.sections.map(s => ({ h2: s.h2, p: s.body })),
    ];
    // Live member count for the place (2026-12-07): the same roster
    // counts the location pages use, baked into the served copy so each
    // place's page carries a real, current fact about its community
    // instead of only a template with the place name swapped in.
    const found = liveCounts ? placeForTagSlug(slug) : null;
    const place = found?.place;
    if (place) {
      const n = (place.type === 'city' ? liveCounts.cities : liveCounts.countries).get(place.slug) || 0;
      if (n > 0) {
        sections.splice(1, 0, {
          h2: `Shia members ${inPhrase(place)}`,
          p: [`There are currently ${n} Shia ${n === 1 ? 'member' : 'members'} ${inPhrase(place)} on Shia Rishta, and every public profile is free to browse — no account is needed to view them. The community grows week by week, so check back if the right person is not here yet.`],
        });
      }
    }
    out['/' + slug] = {
      title: page.title,
      desc: page.desc,
      h1: page.h1,
      lede: page.intro[0] || page.desc,
      sections,
      faq: page.faqs.map(f => ({ q: f.q, a: f.a })),
    };
  }
  return out;
}
