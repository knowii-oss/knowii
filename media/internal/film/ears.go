package film

import (
	"encoding/binary"
	"io"
	"math"
	"slices"
)

const (
	hearRate = 16000
	stepMs   = 100
	stepSize = hearRate * stepMs / second
	silence  = -120.0 // dB: nothing at all

	joinTurns  = 1000 // ms: a shorter pause is a breath
	leastTurn  = 1500 // "yes" and a cough are no turn
	leadOfTurn = 300  // the picture is there before the first word

	goal      = -18.0 // LUFS of each person in the film
	mostGain  = 15.0
	leastGain = -20.0
)

// turn is a time in which somebody speaks, in ms of the recording.
type turn struct{ From, To int64 }

// loudness is what the ears take from one sound: its power in each tenth of a second, weighted as an ear does (ITU-R BS.1770).
type loudness []float64

type filter struct{ b0, b1, b2, a1, a2, z1, z2 float64 }

func (f *filter) next(x float64) float64 {
	y := f.b0*x + f.z1
	f.z1 = f.b1*x - f.a1*y + f.z2
	f.z2 = f.b2*x - f.a2*y
	return y
}

// weighting gives the two filters of the standard, for our rate: a head lifts the high tones, and very low ones do not count.
func weighting() (head, low filter) {
	k := math.Tan(math.Pi * 1681.974450955533 / hearRate)
	q, high := 0.7071752369554196, math.Pow(10, 3.999843853973347/20)
	band := math.Pow(high, 0.4996667741545416)
	a := 1 + k/q + k*k
	head = filter{b0: (high + band*k/q + k*k) / a, b1: 2 * (k*k - high) / a, b2: (high - band*k/q + k*k) / a, a1: 2 * (k*k - 1) / a, a2: (1 - k/q + k*k) / a}
	k, q = math.Tan(math.Pi*38.13547087602444/hearRate), 0.5003270373238773
	a = 1 + k/q + k*k
	return head, filter{b0: 1, b1: -2, b2: 1, a1: 2 * (k*k - 1) / a, a2: (1 - k/q + k*k) / a}
}

// listen reads samples (32 bit, one channel) to their end.
func listen(from io.Reader) (loudness, error) {
	head, low := weighting()
	var all loudness
	step := make([]byte, 4*stepSize)
	for {
		n, err := io.ReadFull(from, step)
		if n < len(step) {
			if err == io.EOF || err == io.ErrUnexpectedEOF {
				err = nil
			}
			return all, err
		}
		power := 0.0
		for i := 0; i < len(step); i += 4 {
			x := float64(math.Float32frombits(binary.LittleEndian.Uint32(step[i:])))
			if x != x || math.Abs(x) > 8 { // no sound has it, and it would stay in the filter
				x = 0
			}
			y := low.next(head.next(x))
			power += y * y
		}
		all = append(all, power/stepSize)
	}
}

func decibel(power float64) float64 { return max(silence, -0.691+10*math.Log10(power+1e-13)) }

// lufs is the loudness of everything that is not a pause, as the standard counts it: blocks of 400 ms, without the quiet ones.
func (l loudness) lufs() float64 {
	var blocks []float64
	for i := 0; i+4 <= len(l); i++ {
		if power := (l[i] + l[i+1] + l[i+2] + l[i+3]) / 4; decibel(power) > -70 {
			blocks = append(blocks, power)
		}
	}
	least := decibel(mean(blocks)) - 10
	return decibel(mean(slices.DeleteFunc(blocks, func(power float64) bool { return decibel(power) <= least })))
}

func mean(all []float64) float64 {
	sum := 0.0
	for _, x := range all {
		sum += x
	}
	return sum / float64(max(1, len(all)))
}

// gain brings a person to the loudness that all have in the film, in dB. A very quiet one is not made as loud as the noise around them.
func (l loudness) gain() float64 {
	now := l.lufs()
	if now <= -70 {
		return 0
	}
	return math.Round(10*min(mostGain, max(leastGain, goal-now))) / 10
}

// turns says when a person speaks. It compares each moment with the loud and the quiet moments of the same person, so a quiet microphone
// speaks too, and a fan or a tone that never pauses does not.
func (l loudness) turns() []turn {
	levels := make([]float64, len(l))
	var sound []float64
	for i, power := range l {
		if levels[i] = decibel(power); levels[i] > -75 {
			sound = append(sound, levels[i])
		}
	}
	if len(sound)*stepMs < leastTurn {
		return nil
	}
	heard := slices.DeleteFunc(slices.Clone(levels), func(x float64) bool { return x <= silence })
	slices.Sort(sound)
	slices.Sort(heard)
	least := max(sound[len(sound)*95/100]-20, heard[len(heard)/10]+6, -60)

	var all []turn
	for i, level := range levels {
		from := int64(i) * stepMs
		if level <= least {
			continue
		}
		if n := len(all); n > 0 && from-all[n-1].To <= joinTurns {
			all[n-1].To = from + stepMs
		} else {
			all = append(all, turn{from, from + stepMs})
		}
	}
	all = slices.DeleteFunc(all, func(t turn) bool { return t.To-t.From < leastTurn })
	for i := range all {
		all[i].From = max(0, all[i].From-leadOfTurn)
	}
	return all
}
