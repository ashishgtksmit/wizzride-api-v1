<?php

/**
 * Item 8e: training modules — scripts (for the AI videos and voice-overs) and quizzes.
 * Written by Claude, to be approved by Ashish (decided 2026-12-03, Q41). Approved 2026-12-04; Hindi and Nepali are in
 * training_hi.php / training_ne.php. 'answer' = index of the right option (never sent to the app). 'video' = file name per language in
 * config training_video_base (null until the video is made). safety = blocks boarding until passed (Q13).
 */

declare(strict_types=1);

$modules = [
    [
        'id' => 'hill_driving',
        'safety' => true,
        'title' => ['en' => 'Hill driving'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. Our roads climb from the plains to some of the highest towns in India. Hills reward a calm driver and punish a hurried one. Let us go through the five habits that keep you and your passengers safe.

One: on a narrow hill road, the vehicle going uphill has the right of way. If you are coming down, find a wide spot and stop early. Starting again on a steep climb is hard and risky for the other driver.

Two: go down in the same gear you would use to go up. Let the engine hold the car. Never coast in neutral, and do not keep your foot on the brake all the way down. Brakes that get too hot stop working. That is called brake fade, and it causes many accidents on long descents.

Three: slow down before a hairpin, not in it. Stay on your own side, keep left, and never cut the corner. On a blind bend, sound the horn once so the driver on the other side knows you are there.

Four: never overtake on a bend, on a bridge, or where you cannot see far ahead. One minute saved is not worth a life.

Five: keep at least three seconds between you and the vehicle in front. On wet or gravel roads, make it six.

Drive the hills like a local: patient, steady, and always ready to stop. Thank you, Captain.
TXT],
        'quiz' => [
            ['q' => ['en' => 'On a narrow hill road, who has the right of way?'],
                'options' => ['en' => ['The vehicle going downhill', 'The vehicle going uphill', 'The bigger vehicle', 'Whoever honks first']], 'answer' => 1],
            ['q' => ['en' => 'What is the safest way to go down a long, steep road?'],
                'options' => ['en' => ['In neutral, to save fuel', 'Foot on the brake all the way', 'In a low gear, letting the engine hold the car', 'As fast as possible, to finish quickly']], 'answer' => 2],
            ['q' => ['en' => 'What is "brake fade"?'],
                'options' => ['en' => ['Brakes that stop working because they got too hot', 'Brake lights that are dim', 'A worn brake pedal', 'Brakes that squeak in the rain']], 'answer' => 0],
            ['q' => ['en' => 'When should you slow down for a hairpin bend?'],
                'options' => ['en' => ['In the middle of the bend', 'Before the bend', 'After the bend', 'Only if it is raining']], 'answer' => 1],
            ['q' => ['en' => 'What should you do at a blind bend?'],
                'options' => ['en' => ['Cut the corner to save time', 'Switch on hazard lights', 'Keep left and sound the horn once', 'Overtake quickly']], 'answer' => 2],
            ['q' => ['en' => 'Where is overtaking allowed?'],
                'options' => ['en' => ['On a bend, if you are fast', 'On a bridge', 'Only where you can clearly see far ahead', 'Anywhere, if you honk']], 'answer' => 2],
            ['q' => ['en' => 'On a wet road, how much gap should you keep to the vehicle in front?'],
                'options' => ['en' => ['1 second', '3 seconds', '6 seconds', 'No gap is needed']], 'answer' => 2],
        ],
        'video' => ['en' => 'hill_driving_en.mp4', 'hi' => 'hill_driving_hi.mp4', 'ne' => 'hill_driving_ne.mp4'],
    ],
    [
        'id' => 'weather_night',
        'safety' => true,
        'title' => ['en' => 'Fog, rain, night and landslides'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. In the hills, the weather can change in minutes. Fog, rain and darkness hide the road, and the monsoon brings landslides. Here is how to stay safe.

In fog, use low beam or fog lamps, never high beam. High beam bounces off the fog and blinds you. Slow down so you can stop within the distance you can see. Follow the left edge of the road, not the tail lights in front of you. Use hazard lights only when you are stopped, not while driving.

In rain, slow down before the road gets dangerous. Check your wipers and tyres every morning in the vehicle check. If the car starts to slide, do not brake hard; ease off the accelerator and steer gently where you want to go.

At night, dip your headlights for oncoming vehicles. Watch for people and animals on the road near villages. If you feel sleepy, stop. Read our fatigue lesson again.

Landslides are the biggest danger in the monsoon. Look for small stones and mud falling on the road; they often come before a big slide. Never stop under a loose slope or a waterfall crossing. If the road is blocked, do not try to drive over the debris. Turn back to a safe place, tell the control room with the Delay or Landslide button in the app, and post a road alert on the Wall to warn other captains.

When the weather is bad, no trip is so urgent that it is worth the risk. Safe arrival is on time. Thank you, Captain.
TXT],
        'quiz' => [
            ['q' => ['en' => 'Which lights should you use in fog?'],
                'options' => ['en' => ['High beam', 'Low beam or fog lamps', 'Hazard lights while driving', 'No lights']], 'answer' => 1],
            ['q' => ['en' => 'When should hazard lights be used?'],
                'options' => ['en' => ['While driving in fog', 'When you are stopped on or beside the road', 'At every bend', 'When overtaking']], 'answer' => 1],
            ['q' => ['en' => 'Your car starts to slide on a wet road. What do you do?'],
                'options' => ['en' => ['Brake hard', 'Accelerate', 'Ease off the accelerator and steer gently', 'Pull the hand brake']], 'answer' => 2],
            ['q' => ['en' => 'What is often a warning sign of a landslide?'],
                'options' => ['en' => ['Small stones and mud falling on the road', 'A clear sky', 'Heavy traffic', 'A cold wind']], 'answer' => 0],
            ['q' => ['en' => 'The road ahead is blocked by debris. What should you do?'],
                'options' => ['en' => ['Drive slowly over it', 'Wait right under the slope', 'Turn back to a safe place and tell the control room', 'Ask passengers to clear it']], 'answer' => 2],
            ['q' => ['en' => 'How can you warn other captains about a blocked road?'],
                'options' => ['en' => ['Post a road alert on the Wall', 'Call each driver', 'Honk three times', 'There is no way']], 'answer' => 0],
            ['q' => ['en' => 'At night, what should you do for oncoming vehicles?'],
                'options' => ['en' => ['Flash high beam', 'Dip your headlights', 'Switch lights off', 'Use hazard lights']], 'answer' => 1],
        ],
        'video' => ['en' => 'weather_night_en.mp4', 'hi' => 'weather_night_hi.mp4', 'ne' => 'weather_night_ne.mp4'],
    ],
    [
        'id' => 'emergencies',
        'safety' => true,
        'title' => ['en' => 'Emergencies: accident, breakdown, SOS'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. We hope you never need this lesson. But if something goes wrong, the first five minutes matter most. Stay calm and follow these steps.

First, make the place safe. Stop, switch on the hazard lights and pull the hand brake. If you can, move the car off the road. Place the warning triangle about fifty metres behind the car. On a hill road, place it before the bend, so drivers coming round the corner can see it in time.

Second, get your passengers to safety. Ask them to stand away from the traffic, on the hill side of the road, not on the valley side and not between vehicles.

Third, get help. Press the red SOS button in the Captain app and choose Accident, Breakdown, Emergency or Landslide. The control room gets your car, your trip and your exact location at once. For an injury or fire, also call one-one-two for emergency help, or one-zero-eight for an ambulance. The SOS screen also has a button to call the control room directly.

Fourth, first aid. Use the first aid kit in the car. Do not move an injured person unless they are in danger where they are, for example from fire or falling stones. Keep them warm and talk to them until help arrives.

Fifth, after a breakdown, do not try a repair on a narrow bend. Wait for the help the control room sends, and keep your passengers informed.

You are the leader in an emergency. Calm, safe and quick. Thank you, Captain.
TXT],
        'quiz' => [
            ['q' => ['en' => 'What is the first thing to do after an accident or breakdown?'],
                'options' => ['en' => ['Post on the Wall', 'Make the place safe: stop, hazard lights, hand brake', 'Call your family', 'Start repairing the car']], 'answer' => 1],
            ['q' => ['en' => 'On a hill road, where should the warning triangle go?'],
                'options' => ['en' => ['Inside the car', 'Right next to the car', 'Before the bend, so drivers see it in time', 'On the roof']], 'answer' => 2],
            ['q' => ['en' => 'Where should passengers wait?'],
                'options' => ['en' => ['Inside the car', 'Between vehicles', 'Away from traffic, on the hill side of the road', 'On the valley side']], 'answer' => 2],
            ['q' => ['en' => 'What does the SOS button in the app send to the control room?'],
                'options' => ['en' => ['Nothing, it only calls', 'Your car, your trip and your exact location', 'Only your name', 'A photo']], 'answer' => 1],
            ['q' => ['en' => 'Which number do you call for emergency help in India?'],
                'options' => ['en' => ['100', '112', '1098', '139']], 'answer' => 1],
            ['q' => ['en' => 'When may you move an injured person?'],
                'options' => ['en' => ['Always, to make them comfortable', 'Only if they are in danger where they are', 'Never', 'Only if they ask']], 'answer' => 1],
            ['q' => ['en' => 'Your car breaks down on a narrow bend. What should you do?'],
                'options' => ['en' => ['Repair it there', 'Make it safe, press SOS Breakdown, and wait for help', 'Leave the passengers and walk away', 'Push it into the valley']], 'answer' => 1],
        ],
        'video' => ['en' => 'emergencies_en.mp4', 'hi' => 'emergencies_hi.mp4', 'ne' => 'emergencies_ne.mp4'],
    ],
    [
        'id' => 'fatigue_phone',
        'safety' => true,
        'title' => ['en' => 'Tiredness, breaks and the phone'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. A tired driver is as dangerous as a drunk one. Many hill accidents happen not because of the road, but because the driver was sleepy or looking at a phone.

Take a break of at least fifteen minutes every four hours of driving. Get out of the car, walk, drink water, and stretch. The Captain app and your car's GPS keep track of your driving time. If you drive four hours without a break, you will see an alert, and it costs points.

Know the warning signs of tiredness: yawning again and again, heavy eyes, missing a turn, or not remembering the last few kilometres. If you notice any of these, stop at the next safe place. Ten minutes of rest is better than a lifetime of regret. Sleep well the night before an early trip.

Now, the phone. Never type, read messages or watch videos while driving. Even a two-second look at the phone at forty kilometres per hour means more than twenty metres driven blind. If you must take a call, use a hands-free set, keep it short, or better, stop the car first. The Captain app is designed to be used when the car is stopped: board passengers, take photos and log fuel only when parked.

Speed is part of this too. Your car's GPS checks your speed against the limit for every road. Driving within the limit keeps your streak going and adds clean driving points every day.

Rested, focused and within the limit. That is a Wizzride Captain. Thank you.
TXT],
        'quiz' => [
            ['q' => ['en' => 'How often should you take a break while driving?'],
                'options' => ['en' => ['Every 8 hours', '15 minutes every 4 hours', 'Only when the passengers ask', 'Never on short trips']], 'answer' => 1],
            ['q' => ['en' => 'Which of these is a warning sign of tiredness?'],
                'options' => ['en' => ['Feeling hungry', 'Yawning again and again and heavy eyes', 'Good music on the radio', 'A clean car']], 'answer' => 1],
            ['q' => ['en' => 'You feel sleepy while driving. What do you do?'],
                'options' => ['en' => ['Drive faster to finish sooner', 'Open the window and continue', 'Stop at the next safe place and rest', 'Drink tea while driving']], 'answer' => 2],
            ['q' => ['en' => 'At 40 km/h, how far does the car go in 2 seconds of looking at the phone?'],
                'options' => ['en' => ['About 2 metres', 'About 5 metres', 'More than 20 metres', 'It does not move']], 'answer' => 2],
            ['q' => ['en' => 'When should you use the Captain app to board passengers or log fuel?'],
                'options' => ['en' => ['While driving slowly', 'Only when the car is stopped', 'At traffic lights while moving', 'Any time']], 'answer' => 1],
            ['q' => ['en' => 'What happens if you drive 4 hours without a break?'],
                'options' => ['en' => ['Nothing', 'An alert, and you lose points', 'You get a badge', 'The car stops']], 'answer' => 1],
        ],
        'video' => ['en' => 'fatigue_phone_en.mp4', 'hi' => 'fatigue_phone_hi.mp4', 'ne' => 'fatigue_phone_ne.mp4'],
    ],
    [
        'id' => 'passenger_care',
        'safety' => false,
        'title' => ['en' => 'Passenger care'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. Every passenger who rides with you decides whether they will travel with Wizzride again. Your care is our brand. Here is what great Captains do.

Be early. Reach the pickup point at least ten minutes before departure. If you are delayed, the passenger can call you through the app; answer politely and give a clear time.

Greet every passenger by name, with a smile. Help with luggage, and load it carefully. Check the PNR or scan the QR code in the app before they board, so the right person is in the right seat.

Keep the car clean inside and out. A clean car, fresh air and a comfortable temperature are noticed by every passenger. No smoking, no chewing tobacco, and no loud music. Ask before you change the music or the air conditioning.

Drive smoothly. Sudden braking and sharp turns make passengers sick on hill roads. If someone feels unwell, stop at a safe place and let them rest.

Respect privacy. Never ask for a passenger's personal number and never share it. The app hides phone numbers for everyone's safety; please keep it that way.

At the drop, help with the luggage again and thank them. After the trip, passengers rate you on behaviour, punctuality, cleanliness and car condition. Five-star ratings add points and count towards the Crowd Favourite badge.

Small things make a big difference. Thank you, Captain.
TXT],
        'quiz' => [
            ['q' => ['en' => 'When should you reach the pickup point?'],
                'options' => ['en' => ['Exactly on time', 'At least 10 minutes early', 'Up to 10 minutes late', 'When the passenger calls']], 'answer' => 1],
            ['q' => ['en' => 'What should you do before a passenger boards?'],
                'options' => ['en' => ['Nothing', 'Check the PNR or scan the QR code in the app', 'Ask for their phone number', 'Ask them to pay cash']], 'answer' => 1],
            ['q' => ['en' => 'Which of these is NOT allowed in the car?'],
                'options' => ['en' => ['Air conditioning', 'Smoking', 'Water bottles', 'Soft music, if the passenger agrees']], 'answer' => 1],
            ['q' => ['en' => 'A passenger feels sick on a hill road. What do you do?'],
                'options' => ['en' => ['Drive faster to arrive sooner', 'Stop at a safe place and let them rest', 'Ignore it', 'Open all windows at speed']], 'answer' => 1],
            ['q' => ['en' => 'May you ask for a passenger\'s personal phone number?'],
                'options' => ['en' => ['Yes, to stay in touch', 'No, never', 'Only for regular passengers', 'Only if they are late']], 'answer' => 1],
            ['q' => ['en' => 'What do passengers rate you on?'],
                'options' => ['en' => ['Only speed', 'Behaviour, punctuality, cleanliness and car condition', 'The music', 'The route']], 'answer' => 1],
        ],
        'video' => ['en' => 'passenger_care_en.mp4', 'hi' => 'passenger_care_hi.mp4', 'ne' => 'passenger_care_ne.mp4'],
    ],
    [
        'id' => 'captain_app',
        'safety' => false,
        'title' => ['en' => 'Using the Captain app'],
        'script' => ['en' => <<<'TXT'
Namaste, Captain. The Captain app is your partner for the whole day. Here is a quick tour.

Every morning, before your first trip, finish the start checklist on the Home screen. Three steps: a selfie check-in, the vehicle check with four photos of the car, and a photo of the meter. You cannot board passengers until it is done. Do it at the car; the app checks that your phone is near the car's GPS.

On the Passengers tab you see today's trip. Board each passenger by scanning their QR code or typing the PNR. Use Call to reach a passenger; the call goes through a masked number, so nobody sees anyone's real number. At the drop, mark the passenger as dropped. If someone does not come, use No-show; the team is told at once.

At the end of the day, take the end meter photo.

When you fill fuel, open Fuel log in the Menu and photograph the receipt. The app reads the litres, rate and amount for you. Keep Full tank on and type the meter reading: that is how your mileage is worked out. Your mileage shows on Home every day.

No signal in the hills? No problem. The app keeps working. Boarding and drops are saved on the phone and sent when the signal returns.

Check the Wall for road alerts from other captains, and post your own. Watch your points, streak and badges in Achievements.

And in any emergency, the red SOS button is always on the screen. Thank you, Captain.
TXT],
        'quiz' => [
            ['q' => ['en' => 'What must you finish before boarding your first passenger?'],
                'options' => ['en' => ['The Wall', 'The start checklist: selfie, vehicle check, meter photo', 'The fuel log', 'Nothing']], 'answer' => 1],
            ['q' => ['en' => 'How do you board a passenger?'],
                'options' => ['en' => ['Scan their QR code or type the PNR', 'Ask their name only', 'Call the office', 'Take their photo']], 'answer' => 0],
            ['q' => ['en' => 'When you call a passenger from the app, who sees your real number?'],
                'options' => ['en' => ['The passenger', 'Nobody, the number is masked', 'Everyone', 'Only the office']], 'answer' => 1],
            ['q' => ['en' => 'To get your mileage, what must you do when filling a full tank?'],
                'options' => ['en' => ['Nothing', 'Keep Full tank on and type the meter reading', 'Call the office', 'Fill only half']], 'answer' => 1],
            ['q' => ['en' => 'There is no signal. What happens when you board a passenger?'],
                'options' => ['en' => ['It is lost', 'It is saved on the phone and sent when the signal returns', 'The app closes', 'You must wait for signal']], 'answer' => 1],
            ['q' => ['en' => 'Where do you see your points, streak and badges?'],
                'options' => ['en' => ['Achievements', 'Fuel log', 'Wall', 'Profile']], 'answer' => 0],
        ],
        'video' => ['en' => 'captain_app_en.mp4', 'hi' => 'captain_app_hi.mp4', 'ne' => 'captain_app_ne.mp4'],
    ],
];

// Hindi and Nepali live in their own files, keyed by module id, in the same question and option order.
foreach (['hi', 'ne'] as $lang) {
    $tr = require __DIR__ . "/training_$lang.php";
    foreach ($modules as &$m) {
        $t = $tr[$m['id']] ?? null;
        if ($t === null) {
            continue;
        }
        $m['title'][$lang] = $t['title'];
        $m['script'][$lang] = $t['script'];
        foreach ($m['quiz'] as $i => &$q) {
            [$q['q'][$lang], $q['options'][$lang]] = $t['quiz'][$i];
        }
        unset($q);
    }
    unset($m);
}

return $modules;
