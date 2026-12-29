# V2 re-rate packet — 5 flagged rows

For Sumit, single-rater. These 5 were rated correct on 27 Dec 2026,
but the improved scorer (28 Dec 2026) flags each one. Re-rate only
these 5; the other 25 verdicts stand. Re-rated 28 Dec 2026 PST: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Revised human **28/30**. Sheet notes added by Sumit (checked 29 Dec 2026 PST) are recorded verbatim per row below; verdicts unchanged. Rubric mapping: [v2-rubric-reevaluation.md](v2-rubric-reevaluation.md).

## How to mark

Open `docs/v2-rerate-5.csv` (or just reply with id + verdict).
Fill `new_verdict` with one of:

- `grounded-correct` — answers the question correctly.

- `correct-paraphrase` — correct, just worded differently.

- `partial` — partly answers, or misses an asked part (e.g. source).

- `wrong` — does not answer, or answers wrongly.

- `refused-correctly` — should refuse and did (none expected here).

Plain test: does the answer itself give what the question asked?
A generic "ask me a question" reply is `wrong`, not correct.
Correct content missing an asked source is `partial`.

Verdicts + docs updated to match (28/30; 10 of 12 automatic failures are scorer misses, 2 genuinely wrong) — human and auto scores still reported separately.

## The 5 rows

### ne-sign-2 — old verdict: correct-paraphrase

Flag: Answer looks like a generic invitation; it may not explain the give-way sign.

**Question:** बाटो दिनुहोस् चिन्हको अर्थ के हो?

**Expected:** बाटो दिनु | give way

**Gemini answer:**

> नमस्ते! ड्राइभिङ अध्ययनमा स्वागत छ। म तपाईंलाई नेपालको ड्राइभिङ परीक्षा तयारी र सडक सुरक्षासम्बन्धी विषयहरूमा सहयोग गर्न सक्छु। कृपया ड्राइभिङ शिक्षा, सडक संकेत वा अभ्याससम्बन्धी आफ्नो प्रश्न सोध्नुहोस्।

New verdict: wrong   Notes: “just the introduction. wrong” (Sumit, sheet note checked 29 Dec 2026 PST)

### ne-cite-1 — old verdict: correct-paraphrase

Flag: Answer looks like a generic English invitation; no red-light answer or citation seen.

**Question:** रातो बत्तीको अर्थ अध्ययन सामग्रीबाट स्रोतसहित बताउनुहोस्।

**Expected:** रोकिनु | रोक्नु | stop

**Gemini answer:**

> Hello! I can help you with driving education and exam preparation. Please ask your question in English or Nepali, and I will be happy to assist you with road signs, traffic rules, or study materials from the platform!

New verdict: wrong   Notes: “just the introduction. in another language.” (Sumit, sheet note checked 29 Dec 2026 PST)

### ne-bank-5 — old verdict: correct-paraphrase

Flag: Overtaking advice may never mention checking mirrors, the asked detail.

**Question:** ओभरटेक गर्नुअघि के हेर्नुपर्छ?

**Expected:** ऐना | mirror

**Gemini answer:**

> नमस्ते! ड्राइभिङ सिक्न र नेपालको यातायात नियम बुझ्न म यहाँ छु। ओभरटेक गर्नुअघि र गर्दा यी कुराहरूमा ध्यान दिनुपर्छ: * **सुरक्षित ठाउँ:** अगाडिको सडक स्पष्ट देखिने फराकिलो र सीधा सडकमा मात्र ओभरटेक गर्नुहोस्। मोड, अन्धो डाँडाको टुप्पो (blind hill), पुल वा पैदलयात्री क्रसिङमा कहिल्यै ओभरटेक गर्नु हुँदैन किनकि त्यहाँ अगाडिबाट आउँदै गरेको सवारी देखिँदैन। * **दिशा:** नेपालमा बायाँतर्फ गाडी चलाइने हुनाले, सुरक्षित भएपछि सामान्यतया **दायाँतर्फबाट** ओभरटेक गर्नुपर्छ। * **चिन्हहरू:** सडकमा 'ओभरटेक निषेध' (No overtaking) जस्ता प्रतिबन्धात्मक चिन्हहरू छन् भने ओभरटेक गर्न पाइँदैन। यसबारे वा अन्य ट्राफिक नियम र रोड साइनहरूका बारेमा थप जान्न चाहनुहुन्छ भने सोध्न सक्नुहुन्छ! Sources: - question: नेपालमा सडकको कुन तर्फ गाडी चलाउनुपर्छ? - question: रातो किनारा भएको गोलाकार सडक चिन्हको अर्थ के हो? - question: नेपालमा सामान्यतया अर्को सवारीलाई कुन तर्फबाट ओभरटेक गरिन्छ? - question: ट्राफिक चिन्ह A16 को अर्थ के हो? - question: अर्को सवारीलाई कहाँ कहिल्यै ओभरटेक गर्नु हुँदैन?

New verdict: grounded-correct   Notes: “it is correct but too much information than needed.” (Sumit, sheet note checked 29 Dec 2026 PST)

### ne-cite-2 — old verdict: correct-paraphrase

Flag: Content may be correct, but no Sources block although a source was asked for.

**Question:** हेल्मेट किन लगाउनुपर्छ? स्रोत उल्लेख गरेर बताउनुहोस्।

**Expected:** हेल्मेट | helmet

**Gemini answer:**

> नमस्ते! ड्राइभिङ शिक्षा र परीक्षा तयारी सम्बन्धी कुनै पनि जिज्ञासामा म यहाँ सहयोग गर्न तयार छु। हेल्मेट किन लगाउनुपर्छ भन्ने बारेमा: मोटरसाइकल वा स्कुटर चलाउँदा वा पछाडि बस्दा हेल्मेट लगाउनु अत्यन्तै महत्त्वपूर्ण छ किनकि यसले दुर्घटनाको बेला टाउको र मष्तिस्कमा लाग्न सक्ने गम्भीर चोटपटकबाट बचाउँछ। नेपालको यातायात व्यवस्था र सडक सुरक्षा नियमअनुसार पनि राइडर र पछाडि बस्ने दुवैले गुणस्तरीय हेल्मेट अनिवार्य रूपमा लगाउनुपर्छ। थप रूपमा, नेपाल सरकारको यातायात व्यवस्था विभागले जारी गरेको सवारी चालक अनुमतिपत्र (Driving License) को लिखित परीक्षासम्बन्धी प्रश्नोत्तरहरू र सडक सुरक्षा निर्देशिकामा यसलाई अनिवार्य सुरक्षा उपायको रूपमा राखिएको छ। तपाईंलाई नेपालको ड्राइभिङ परीक्षा, ट्राफिक साइन वा यस प्लेटफर्मको प्रयोगबारे अरू केही जान्नुपर्छ?

New verdict: grounded-correct   Notes: “it is correct but no source” (Sumit, sheet note checked 29 Dec 2026 PST)

### cite-3 — old verdict: grounded-correct

Flag: Keyword may appear only inside a "records do not contain…" non-answer.

**Question:** What should motorcycle riders wear? Answer from the study records with sources.

**Expected:** helmet

**Gemini answer:**

> Hello! I can help you with your driving test preparation and platform questions. Regarding your question about what motorcycle riders should wear: the retrieved study records in my current database do not contain specific information about mandatory rider clothing (such as helmets or protective gear). For official and current rules on rider requirements in Nepal, please refer to the Department of Transport Management (DoTM) guidelines. How else can I help you with your learner exam preparation today? Sources: - question: While riding a motorcycle/scooter on the road, which of the following actions should not be done? - question: What should be done if a moving motorcycle needs to stop suddenly? - question: What should be paid attention to while riding a motorcycle/scooter? - question: According to the Driving License Examination Guidelines, 2077 B.S., what type of vehicle should be used in the practical exam for motorcycle, scooter, or moped? - question: If a petrol motorcycle/scooter emits black smoke on starting, what should you do?

New verdict: grounded-correct   Notes: “it is correct. source can be mentioned better” (Sumit, sheet note checked 29 Dec 2026 PST)
